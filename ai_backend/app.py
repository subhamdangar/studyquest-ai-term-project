import os
import io
import json
import re
import html
import requests
from flask import Flask, request, jsonify
from google import genai
from google.genai import types
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.lib.units import cm
from reportlab.lib import colors
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, HRFlowable
from reportlab.platypus import ListFlowable, ListItem

# Bypass Werkzeug dev-server trusted-host check so Docker container calls work
from werkzeug import serving as _ws
_ws._TrustedHostsMiddleware = lambda app, trusted: app  # type: ignore

import logging
app = Flask(__name__)
app.config["TRUSTED_HOSTS"] = None
logging.basicConfig(level=logging.INFO)
app.logger.setLevel(logging.INFO)

@app.route("/")
def root():
    return jsonify({"status": "ok", "service": "StudyQuest AI Backend"}), 200

GEMINI_API_KEY = os.environ.get("GEMINI_API_KEY", "")
MOODLE_URL     = os.environ.get("MOODLE_URL", "http://host.docker.internal:8080")
MOODLE_USER    = os.environ.get("MOODLE_USER", "admin")
MOODLE_PASS    = os.environ.get("MOODLE_PASS", "")

client = genai.Client(api_key=GEMINI_API_KEY)
MODEL  = "gemini-2.5-flash-lite"


class _FixedSession(requests.Session):
    def send(self, prep, **kwargs):
        prep.url = prep.url.replace(
            "http://localhost:8080", "http://host.docker.internal:8080"
        )
        return super().send(prep, **kwargs)


_token_session = _FixedSession()
_token_session.headers.update({"Host": "localhost:8080"})
_admin_session = _FixedSession()
_admin_session.headers.update({"Host": "localhost:8080"})

_cached_token    = None
_admin_logged_in = False


def get_admin_token():
    global _cached_token
    if _cached_token:
        return _cached_token
    r = _token_session.post(
        f"{MOODLE_URL}/login/token.php",
        data={"username": MOODLE_USER, "password": MOODLE_PASS,
              "service": "moodle_mobile_app"},
        timeout=15,
    )
    r.raise_for_status()
    data = r.json()
    if "token" not in data:
        raise RuntimeError(f"Could not get token: {data}")
    _cached_token = data["token"]
    app.logger.info("WS token acquired.")
    return _cached_token


def invalidate_token():
    global _cached_token
    _cached_token = None


def moodle_api(function, params):
    token   = get_admin_token()
    url     = f"{MOODLE_URL}/webservice/rest/server.php"
    payload = {"wstoken": token, "wsfunction": function,
               "moodlewsrestformat": "json", **params}
    r = _token_session.post(url, data=payload, timeout=60)
    r.raise_for_status()
    result = r.json()
    if isinstance(result, dict) and result.get("errorcode") == "invalidtoken":
        invalidate_token()
        payload["wstoken"] = get_admin_token()
        r = _token_session.post(url, data=payload, timeout=60)
        r.raise_for_status()
        result = r.json()
    if isinstance(result, dict) and "exception" in result:
        raise RuntimeError(f"Moodle API [{function}]: {result.get('message', result)}")
    return result


def ensure_admin_login():
    global _admin_logged_in
    if _admin_logged_in:
        return
    lp = _admin_session.get(f"{MOODLE_URL}/login/index.php", timeout=15)
    lp.raise_for_status()
    m  = re.search(r'name="logintoken"\s+value="([^"]+)"', lp.text)
    lt = m.group(1) if m else ""
    r  = _admin_session.post(
        f"{MOODLE_URL}/login/index.php",
        data={"username": MOODLE_USER, "password": MOODLE_PASS,
              "logintoken": lt, "anchor": ""},
        allow_redirects=True, timeout=15,
    )
    r.raise_for_status()
    if "loginerrormessage" in r.text:
        raise RuntimeError("Admin login failed")
    _admin_logged_in = True
    app.logger.info("Admin session established.")


def parse_form(html_text):
    """
    Extract ALL form fields: <input>, <select>, and <textarea>.
    All values are html.unescape()d — critical for availabilityconditionsjson.
    """
    fields = {}

    # --- <input> tags ---
    for tag in re.findall(r'<input([^>]+)>', html_text, re.IGNORECASE):
        tm  = re.search(r'type=["\'](\w+)["\']', tag, re.IGNORECASE)
        ft  = tm.group(1).lower() if tm else "text"
        if ft in ("submit", "button", "image", "reset"):
            continue
        nm  = re.search(r'name="([^"]+)"', tag) or re.search(r"name='([^']+)'", tag)
        val = re.search(r'value="([^"]*)"', tag) or re.search(r"value='([^']*)'", tag)
        if nm and nm.group(1) not in fields:
            fields[nm.group(1)] = html.unescape(val.group(1) if val else "")

    # --- <select> tags ---
    for sel_tag, sel_body in re.findall(
        r'<select([^>]+)>(.*?)</select>', html_text, re.IGNORECASE | re.DOTALL
    ):
        nm = re.search(r'name="([^"]+)"', sel_tag) or re.search(r"name='([^']+)'", sel_tag)
        if not nm:
            continue
        field_name = nm.group(1)
        ov = (re.search(r'value="([^"]*)"[^>]*selected', sel_body, re.IGNORECASE) or
              re.search(r'selected[^>]*value="([^"]*)"', sel_body, re.IGNORECASE))
        # For multi-selects (name ends in []), skip if nothing selected —
        # the sibling hidden field with _qf__force_multiselect_submission handles it.
        if field_name.endswith('[]'):
            if ov and ov.group(1):
                fields[field_name] = html.unescape(ov.group(1))
            # else: skip — hidden field already signals "no selection"
        else:
            if ov is None:
                ov = re.search(r'value="([^"]*)"', sel_body, re.IGNORECASE)
            fields[field_name] = html.unescape(ov.group(1)) if ov else ""

    # --- <textarea> tags (THIS IS THE KEY FIX — availabilityconditionsjson lives here) ---
    for ta_tag, ta_body in re.findall(
        r'<textarea([^>]+)>(.*?)</textarea>', html_text, re.IGNORECASE | re.DOTALL
    ):
        nm = re.search(r'name="([^"]+)"', ta_tag) or re.search(r"name='([^']+)'", ta_tag)
        if nm and nm.group(1) not in fields:
            fields[nm.group(1)] = html.unescape(ta_body.strip())

    return fields


def markdown_to_pdf(md_text: str) -> bytes:
    """Convert markdown text to PDF bytes using reportlab."""
    buf = io.BytesIO()
    doc = SimpleDocTemplate(buf, pagesize=A4,
                            leftMargin=2*cm, rightMargin=2*cm,
                            topMargin=2*cm, bottomMargin=2*cm)
    styles = getSampleStyleSheet()

    h1 = ParagraphStyle('H1', parent=styles['Heading1'], fontSize=18, spaceAfter=10,
                        textColor=colors.HexColor('#1a237e'))
    h2 = ParagraphStyle('H2', parent=styles['Heading2'], fontSize=14, spaceAfter=6,
                        textColor=colors.HexColor('#283593'), spaceBefore=12)
    body = ParagraphStyle('Body', parent=styles['Normal'], fontSize=11, leading=16,
                          spaceAfter=4)
    bold_style = ParagraphStyle('Bold', parent=body, fontName='Helvetica-Bold')
    bullet = ParagraphStyle('Bullet', parent=body, leftIndent=20, spaceAfter=3)

    story = []
    for line in md_text.splitlines():
        stripped = line.strip()
        if not stripped:
            story.append(Spacer(1, 6))
            continue
        if stripped.startswith('# '):
            story.append(Paragraph(stripped[2:], h1))
            story.append(HRFlowable(width='100%', thickness=1,
                                    color=colors.HexColor('#1a237e'), spaceAfter=8))
        elif stripped.startswith('## '):
            story.append(Paragraph(stripped[3:], h2))
        elif stripped.startswith('### '):
            story.append(Paragraph(stripped[4:], bold_style))
        elif stripped.startswith(('- ', '* ')):
            # Inline **bold** rendering
            text = stripped[2:]
            text = re.sub(r'\*\*(.+?)\*\*', r'<b>\1</b>', text)
            story.append(Paragraph('• ' + text, bullet))
        else:
            text = re.sub(r'\*\*(.+?)\*\*', r'<b>\1</b>', stripped)
            story.append(Paragraph(text, body))

    doc.build(story)
    return buf.getvalue()


def upload_draft(filename, content, mimetype="text/plain"):
    token = get_admin_token()
    r = _token_session.post(
        f"{MOODLE_URL}/webservice/upload.php",
        data={"token": token, "filearea": "draft", "itemid": 0},
        files={"file_1": (filename, content, mimetype)},
        timeout=60,
    )
    r.raise_for_status()
    result = r.json()
    if isinstance(result, dict) and "exception" in result:
        raise RuntimeError(f"Draft upload failed: {result}")
    if isinstance(result, dict) and result.get("errorcode"):
        raise RuntimeError(f"Draft upload error: {result.get('error', result)}")
    itemid = int(result[0]["itemid"])
    app.logger.info("Uploaded '%s' → draft itemid %s", filename, itemid)
    return itemid


def upload_notes_to_folder(folder_cmid, filename, content):
    ensure_admin_login()

    # GET the edit form first — it already contains a draft area with the existing files
    edit_url = f"{MOODLE_URL}/course/modedit.php?update={folder_cmid}&return=1&sr=0"
    form_r   = _admin_session.get(edit_url, timeout=20)
    form_r.raise_for_status()
    fields   = parse_form(form_r.text)

    existing_draft_id = fields.get("files", "0")
    app.logger.info("Folder form: sesskey=%s existing_draft=%s",
                    fields.get("sesskey", "?"), existing_draft_id)

    # Upload the new file INTO the existing draft — this APPENDS without removing the PDF
    token = get_admin_token()
    r = _token_session.post(
        f"{MOODLE_URL}/webservice/upload.php",
        data={"token": token, "filearea": "draft", "itemid": existing_draft_id},
        files={"file_1": (filename, content, "application/pdf" if filename.endswith(".pdf") else "text/plain")},
        timeout=60,
    )
    r.raise_for_status()
    up_result = r.json()
    if isinstance(up_result, dict) and "exception" in up_result:
        raise RuntimeError(f"Draft upload failed: {up_result}")
    app.logger.info("Appended '%s' to draft %s", filename, existing_draft_id)

    avail = fields.get("availabilityconditionsjson", "")
    # Empty string means "no conditions" and is valid — only reset if it's non-empty but broken JSON
    if avail:
        try:
            json.loads(avail)
        except json.JSONDecodeError:
            fields["availabilityconditionsjson"] = ""

    # files field stays as existing_draft_id (now contains original PDF + new notes)
    fields["submitbutton"] = "Save and return to course"
    fields.pop("cancel", None)

    sesskey = fields.get("sesskey", "")
    post_url = f"{MOODLE_URL}/course/modedit.php?update={folder_cmid}&return=1&sr=0&sesskey={sesskey}"

    app.logger.info("POSTing folder form (%d fields) to %s", len(fields), post_url)
    save_r = _admin_session.post(post_url, data=fields, allow_redirects=True, timeout=30)
    app.logger.info("Folder save: status=%s url=%s", save_r.status_code, save_r.url)

    if save_r.status_code == 404 or "modedit" in save_r.url:
        # Try to find the real error message in the page body
        err = re.search(
            r'(Coding error[^<]{0,300}|Invalid [^<]{0,200}|<p[^>]*class="[^"]*errormessage[^"]*"[^>]*>([^<]+)<)',
            save_r.text, re.IGNORECASE
        )
        app.logger.warning("Folder save failed: %s", err.group(0)[:200] if err else "unknown error")
        app.logger.warning("body[:800]:\n%s", save_r.text[:800])
        return False

    return True


def create_moodle_quiz(course_id, section_num, mcq_list):
    """
    section_num: the section NUMBER (sectionnum / order in course, 0-indexed from General).
    This is NOT the section DB id — modedit.php?section= uses section number.
    """
    ensure_admin_login()

    form_url = (f"{MOODLE_URL}/course/modedit.php"
                f"?add=quiz&type=&course={course_id}&section={section_num}"
                f"&return=0&sr=0")
    form_r = _admin_session.get(form_url, timeout=20)
    form_r.raise_for_status()
    fields = parse_form(form_r.text)

    sesskey = fields.get("sesskey", "")
    avail   = fields.get("availabilityconditionsjson", "")
    app.logger.info("Quiz form: sesskey=%s module=%s availjson=%s",
                    sesskey, fields.get("module", "?"), avail[:120])

    # Empty string is valid "no conditions" — only reset if non-empty but broken JSON
    if avail:
        try:
            json.loads(avail)
        except json.JSONDecodeError:
            fields["availabilityconditionsjson"] = ""

    intro_draft = upload_draft("intro.html", b"Auto-generated by StudyQuest AI.", "text/html")

    # Only override the minimum fields — let all other form defaults pass through
    fields["name"]              = "AI Generated Quiz"
    fields["introeditor[text]"] = "<p>Auto-generated by StudyQuest AI.</p>"
    fields["introeditor[format]"] = "1"
    fields["introeditor[itemid]"] = str(intro_draft)
    # Disable "require passing grade" completion — it errors when gradepass is unset
    fields["completionpassgrade"] = "0"
    # No time restrictions — 0 means "always open"
    fields["timeopen[enabled]"]  = "0"
    fields["timeclose[enabled]"] = "0"
    fields["submitbutton"]      = "Save and return to course"
    fields.pop("submitbutton2", None)
    fields.pop("cancel", None)

    # sesskey as query param AND in body — Moodle requires both
    post_url = (f"{MOODLE_URL}/course/modedit.php"
                f"?add=quiz&type=&course={course_id}&section={section_num}"
                f"&return=0&sr=0&sesskey={sesskey}")

    app.logger.info("POSTing quiz form (%d fields) to %s", len(fields), post_url)
    submit_r = _admin_session.post(post_url, data=fields, allow_redirects=True, timeout=30)
    app.logger.info("Quiz submit: status=%s url=%s", submit_r.status_code, submit_r.url)

    if submit_r.status_code == 404:
        submit_r.raise_for_status()

    # Check if we bounced back (still on modedit)
    if "modedit" in submit_r.url or submit_r.status_code not in (200, 303):
        title = re.search(r'<title>([^<]+)</title>', submit_r.text)
        # Extract validation errors — search whole body
        errors = re.findall(
            r'<span[^>]*class="[^"]*error[^"]*"[^>]*>([^<]+)</span>|'
            r'<div[^>]*class="[^"]*error[^"]*"[^>]*>\s*([^<]{3,})',
            submit_r.text, re.IGNORECASE
        )
        err_msgs = [next(g for g in e if g and len(g.strip()) > 2) for e in errors if any(e)]
        err_msgs = [m.strip() for m in err_msgs if m.strip()][:10]
        # Also search for required field labels
        req_errors = re.findall(r'id_error_([^"\'<\s]+)', submit_r.text)[:10]
        app.logger.error("Quiz submit failed.\nTitle: %s\nValidation errors: %s\nRequired fields: %s\nbody[3000:6000]:\n%s",
                         title.group(1) if title else "?", err_msgs, req_errors,
                         submit_r.text[3000:6000])
        raise RuntimeError(f"Quiz form bounced back. Validation errors: {err_msgs} Required: {req_errors}")

    # Extract the cmid from the redirect destination
    cmid_m = (re.search(r'mod/quiz/view\.php\?id=(\d+)', submit_r.text) or
              re.search(r'mod/quiz/view\.php\?id=(\d+)', submit_r.url) or
              re.search(r'[?&]id=(\d+)', submit_r.url))

    if not cmid_m:
        app.logger.error("Quiz cmid not found.\nURL: %s\nBody[:3000]:\n%s",
                         submit_r.url, submit_r.text[:3000])
        raise RuntimeError("Quiz cmid not found after form submission")

    quiz_cmid = int(cmid_m.group(1))
    app.logger.info("Quiz cmid=%s", quiz_cmid)

    cm_info = moodle_api("core_course_get_course_module", {"cmid": quiz_cmid})
    quiz_id = int(cm_info["cm"]["instance"])

    # contextid not returned by get_course_module — look it up from course contents
    ctx_id = None
    sections = moodle_api("core_course_get_contents", {"courseid": course_id})
    for s in sections:
        for mod in s.get("modules", []):
            if mod.get("id") == quiz_cmid:
                ctx_id = int(mod["contextid"])
                break
        if ctx_id:
            break
    if not ctx_id:
        raise RuntimeError(f"Could not find contextid for quiz cmid={quiz_cmid}")

    # Use the PHP helper endpoint (in our plugin) to create questions via Moodle's internal API.
    # core_question_create_questions doesn't exist in this Moodle version.
    token = get_admin_token()
    php_url = MOODLE_URL.replace("host.docker.internal", "studyquest_moodle").replace(":8080", "") + \
              "/local/studyquestai/create_quiz_questions.php"
    payload = {
        "token":      token,
        "quiz_id":    quiz_id,
        "quiz_cmid":  quiz_cmid,
        "course_id":  course_id,
        "context_id": ctx_id,
        "questions":  mcq_list,
    }
    app.logger.info("Calling PHP question helper: %s (quiz_id=%s ctx_id=%s)", php_url, quiz_id, ctx_id)
    php_r = _token_session.post(php_url, json=payload, timeout=60)
    php_r.raise_for_status()
    php_result = php_r.json()
    if php_result.get("status") != "ok":
        raise RuntimeError(f"PHP question helper error: {php_result.get('error')}")

    q_ids = php_result.get("question_ids", [])
    app.logger.info("All %d questions added via PHP helper. IDs: %s", len(q_ids), q_ids)
    return quiz_cmid


@app.route("/health", methods=["GET"])
def health():
    moodle_status = "ok"
    try:
        get_admin_token()
    except Exception as e:
        moodle_status = str(e)
    return jsonify({"status": "ok", "model": MODEL, "moodle_auth": moodle_status})


@app.route("/generate", methods=["POST"])
def generate():
    raw = request.get_data()
    app.logger.info("generate raw body (%d bytes): %r", len(raw), raw[:300])

    data = request.get_json(force=True, silent=True)
    if data is None:
        app.logger.error("generate: failed to parse JSON body: %r", raw[:500])
        return jsonify({"error": "Invalid or empty JSON body", "raw": raw.decode("utf-8", errors="replace")[:200]}), 400

    pdf_url    = data.get("pdf_url")
    folder_id  = int(data.get("folder_id",  0))
    course_id  = int(data.get("course_id",  0))
    section_id = int(data.get("section_id", 0))  # section DB id (from $cm->section)
    context_id = int(data.get("folder_context_id", 0))

    app.logger.info("generate: folder_id=%s course_id=%s section_id=%s context_id=%s pdf_url=%s",
                    folder_id, course_id, section_id, context_id, pdf_url)

    if not pdf_url:
        return jsonify({"error": "pdf_url is required"}), 400

    # Translate section DB id → section number (sectionnum) for modedit.php URL
    section_num = section_id  # fallback: assume it might already be section number
    try:
        sections = moodle_api("core_course_get_contents", {"courseid": course_id})
        for s in sections:
            if s["id"] == section_id:
                section_num = s["section"]
                break
    except Exception as e:
        app.logger.warning("Could not resolve section num for id=%s: %s", section_id, e)

    app.logger.info("section_id=%s → section_num=%s", section_id, section_num)

    token         = get_admin_token()
    pdf_fetch_url = pdf_url.replace("http://localhost:8080", "http://host.docker.internal:8080")
    app.logger.info("Fetching PDF: %s", pdf_fetch_url)
    try:
        pdf_resp = _token_session.get(pdf_fetch_url, params={"token": token}, timeout=90)
        pdf_resp.raise_for_status()
    except Exception as e:
        app.logger.error("PDF fetch failed for %s: %s", pdf_fetch_url, e)
        return jsonify({"error": f"Could not fetch PDF from Moodle: {e}"}), 502
    pdf_bytes = pdf_resp.content
    app.logger.info("PDF: %d bytes", len(pdf_bytes))

    app.logger.info("Generating notes...")
    notes_md = client.models.generate_content(
        model=MODEL,
        contents=[
            types.Part.from_bytes(data=pdf_bytes, mime_type="application/pdf"),
            types.Part.from_text(text=
                "You are an expert academic tutor creating comprehensive self-contained study notes. "
                "A student reading these notes must fully understand the topic WITHOUT needing to read the original document. "
                "Structure the notes in Markdown using EXACTLY this section order for each major topic:\n\n"
                "# [Document Title]\n\n"
                "## Overview\n"
                "A concise introduction to what this document covers and why it matters.\n\n"
                "For each major concept or topic in the document, create a section with these four sub-sections:\n\n"
                "## [Topic Name]\n\n"
                "### Technical Explanation\n"
                "Precise, formal definition and explanation using correct domain terminology. "
                "Include relevant formulas, classifications, or technical details as bullet points.\n\n"
                "### Conceptual Explanation\n"
                "The same concept explained in plain, simple language as if talking to someone with no background. "
                "Include at least one concrete real-world analogy or everyday example.\n\n"
                "### Illustrative Examples\n"
                "Two or three specific worked examples or case studies drawn from the document content.\n\n"
                "### Memory Aid\n"
                "A mnemonic, acronym, vivid analogy, or memorable trick to help retain this concept long-term.\n\n"
                "---\n\n"
                "End with:\n\n"
                "## Summary\n"
                "A concise recap of all key concepts covered, as bullet points.\n\n"
                "Use **bold** for all key terms. Return ONLY Markdown, no preamble."
            ),
        ]
    ).text
    app.logger.info("Notes: %d chars", len(notes_md))

    app.logger.info("Generating MCQs...")
    raw = client.models.generate_content(
        model=MODEL,
        contents=[
            types.Part.from_bytes(data=pdf_bytes, mime_type="application/pdf"),
            types.Part.from_text(text=
                "Generate exactly 10 MCQs from the PDF. "
                "Return ONLY valid JSON array, no fences, no markdown: "
                '[{"question":"...","options":["option text only","...","...","..."],'
                '"correct":0,"explanation":"..."}] '
                "IMPORTANT: Do NOT include A. B. C. D. or a) b) c) d) prefixes in the option text."
            ),
        ]
    ).text.strip()

    # Strip markdown fences and extract the JSON array robustly
    start = raw.find("[")
    end = raw.rfind("]")
    if start != -1 and end != -1:
        raw = raw[start:end+1]
    mcq_list = json.loads(raw.strip())
    # Strip any A. / B. / a) / b) prefixes Gemini may have included despite instructions
    for q in mcq_list:
        q["options"] = [re.sub(r'^[A-Da-d][.)]\s*', '', opt).strip() for opt in q["options"]]
    app.logger.info("MCQs: %d", len(mcq_list))

    notes_uploaded = False
    try:
        pdf_bytes = markdown_to_pdf(notes_md)
        app.logger.info("Notes PDF: %d bytes", len(pdf_bytes))
        notes_uploaded = upload_notes_to_folder(
            folder_cmid=folder_id,
            filename="AI_Study_Notes.pdf",
            content=pdf_bytes,
        )
        app.logger.info("Notes uploaded: %s", notes_uploaded)
    except Exception as e:
        app.logger.warning("Notes upload failed: %s", e)

    quiz_cmid = None
    try:
        quiz_cmid = create_moodle_quiz(course_id, section_num, mcq_list)
        app.logger.info("Quiz cmid: %s", quiz_cmid)
    except Exception as e:
        app.logger.warning("Quiz creation failed: %s", e)

    return jsonify({
        "notes_markdown": notes_md,
        "mcq_list":       mcq_list,
        "quiz_cmid":      quiz_cmid,
        "notes_uploaded": notes_uploaded,
    })


if __name__ == "__main__":
    app.run(host="0.0.0.0", port=5001, debug=False)
