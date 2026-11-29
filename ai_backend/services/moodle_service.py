"""
Moodle integration: authentication, uploads, quiz creation.
"""

import html
import json
import re
import logging
import uuid

import requests

from config import MOODLE_URL, MOODLE_USER, MOODLE_PASS

logger = logging.getLogger("studyquest.moodle")

# ---------------------------------------------------------------------------
# Persistent HTTP sessions and cached state
# ---------------------------------------------------------------------------
_token_session = requests.Session()
_admin_session = requests.Session()
_cached_token: str | None = None
_admin_logged_in: bool = False


# ---------------------------------------------------------------------------
# Token helpers
# ---------------------------------------------------------------------------

def get_admin_token() -> str:
    """Obtain (and cache) a Moodle webservice token."""
    global _cached_token
    if _cached_token:
        return _cached_token
    r = _token_session.post(
        f"{MOODLE_URL}/login/token.php",
        data={
            "username": MOODLE_USER,
            "password": MOODLE_PASS,
            "service": "moodle_mobile_app",
        },
        timeout=15,
    )
    r.raise_for_status()
    data = r.json()
    if "token" not in data:
        raise RuntimeError(f"Could not get token: {data}")
    _cached_token = data["token"]
    logger.info("WS token acquired.")
    return _cached_token


def invalidate_token() -> None:
    global _cached_token
    _cached_token = None


# ---------------------------------------------------------------------------
# Generic Moodle WS API wrapper
# ---------------------------------------------------------------------------

def moodle_api(function: str, params: dict) -> dict | list:
    """Call a Moodle webservice function, with automatic token refresh."""
    token = get_admin_token()
    url = f"{MOODLE_URL}/webservice/rest/server.php"
    payload = {
        "wstoken": token,
        "wsfunction": function,
        "moodlewsrestformat": "json",
        **params,
    }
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
        raise RuntimeError(
            f"Moodle API [{function}]: {result.get('message', result)}"
        )
    return result


# ---------------------------------------------------------------------------
# Admin browser-session login
# ---------------------------------------------------------------------------

def ensure_admin_login() -> None:
    """Log in to Moodle via the browser form (needed for modedit.php)."""
    global _admin_logged_in
    if _admin_logged_in:
        return
    lp = _admin_session.get(f"{MOODLE_URL}/login/index.php", timeout=15)
    lp.raise_for_status()
    m = re.search(r'name="logintoken"\s+value="([^"]+)"', lp.text)
    lt = m.group(1) if m else ""
    r = _admin_session.post(
        f"{MOODLE_URL}/login/index.php",
        data={
            "username": MOODLE_USER,
            "password": MOODLE_PASS,
            "logintoken": lt,
            "anchor": "",
        },
        allow_redirects=True,
        timeout=15,
    )
    r.raise_for_status()
    if "loginerrormessage" in r.text:
        raise RuntimeError("Admin login failed")
    _admin_logged_in = True
    logger.info("Admin session established.")


# ---------------------------------------------------------------------------
# HTML form parser
# ---------------------------------------------------------------------------

def parse_form(html_text: str) -> dict[str, str]:
    """
    Extract ALL form fields: <input>, <select>, and <textarea>.
    All values are html.unescape()d — critical for availabilityconditionsjson.
    """
    fields: dict[str, str] = {}

    # --- <input> tags ---
    for tag in re.findall(r"<input([^>]+)>", html_text, re.IGNORECASE):
        tm = re.search(r"type=[\"'](\w+)[\"']", tag, re.IGNORECASE)
        ft = tm.group(1).lower() if tm else "text"
        if ft in ("submit", "button", "image", "reset"):
            continue
        nm = re.search(r'name="([^"]+)"', tag) or re.search(
            r"name='([^']+)'", tag
        )
        val = re.search(r'value="([^"]*)"', tag) or re.search(
            r"value='([^']*)'", tag
        )
        if nm and nm.group(1) not in fields:
            fields[nm.group(1)] = html.unescape(val.group(1) if val else "")

    # --- <select> tags ---
    for sel_tag, sel_body in re.findall(
        r"<select([^>]+)>(.*?)</select>", html_text, re.IGNORECASE | re.DOTALL
    ):
        nm = re.search(r'name="([^"]+)"', sel_tag) or re.search(
            r"name='([^']+)'", sel_tag
        )
        if not nm:
            continue
        field_name = nm.group(1)
        ov = re.search(
            r'value="([^"]*)"[^>]*selected', sel_body, re.IGNORECASE
        ) or re.search(
            r'selected[^>]*value="([^"]*)"', sel_body, re.IGNORECASE
        )
        if field_name.endswith("[]"):
            if ov and ov.group(1):
                fields[field_name] = html.unescape(ov.group(1))
        else:
            if ov is None:
                ov = re.search(r'value="([^"]*)"', sel_body, re.IGNORECASE)
            fields[field_name] = html.unescape(ov.group(1)) if ov else ""

    # --- <textarea> tags ---
    for ta_tag, ta_body in re.findall(
        r"<textarea([^>]+)>(.*?)</textarea>", html_text, re.IGNORECASE | re.DOTALL
    ):
        nm = re.search(r'name="([^"]+)"', ta_tag) or re.search(
            r"name='([^']+)'", ta_tag
        )
        if nm and nm.group(1) not in fields:
            fields[nm.group(1)] = html.unescape(ta_body.strip())

    return fields


# ---------------------------------------------------------------------------
# Draft-area upload helper
# ---------------------------------------------------------------------------

def upload_draft(filename: str, content: bytes, mimetype: str = "text/plain") -> int:
    """Upload a file into a fresh Moodle draft area. Returns the itemid."""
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
        raise RuntimeError(
            f"Draft upload error: {result.get('error', result)}"
        )
    itemid = int(result[0]["itemid"])
    logger.info("Uploaded '%s' → draft itemid %s", filename, itemid)
    return itemid


# ---------------------------------------------------------------------------
# Upload notes PDF into an existing Moodle Folder activity
# ---------------------------------------------------------------------------

def upload_notes_to_folder(
    folder_cmid: int, filename: str, content: bytes
) -> bool:
    """
    Upload an AI-generated file into an existing Moodle Folder.

    Flow:
        Existing Folder -> obtain its draft item
        -> upload new file to that draft
        -> submit Folder edit form
        -> verify the file exists in the Folder page

    Returns:
        True only if Moodle appears to have successfully saved the file.
    """
    ensure_admin_login()

    # 1. Open the existing Folder edit page
    edit_url = (
        f"{MOODLE_URL}/course/modedit.php"
        f"?update={folder_cmid}&return=1&sr=0"
    )
    logger.info("Opening Moodle Folder edit page: cmid=%s", folder_cmid)
    form_r = _admin_session.get(edit_url, timeout=20)
    form_r.raise_for_status()

    fields = parse_form(form_r.text)

    draft_id = fields.get("files")
    if not draft_id:
        raise RuntimeError(
            "Could not find the Moodle Folder draft item ID from the edit form."
        )
    try:
        draft_id = int(draft_id)
    except (TypeError, ValueError):
        raise RuntimeError(f"Invalid Moodle draft item ID: {draft_id}")

    logger.info("Moodle Folder draft item ID: %s", draft_id)

    # 2. Upload file into the existing draft
    token = get_admin_token()
    mime_type = (
        "application/pdf" if filename.lower().endswith(".pdf") else "text/plain"
    )
    logger.info("Uploading '%s' to Moodle draft %s", filename, draft_id)

    upload_r = _token_session.post(
        f"{MOODLE_URL}/webservice/upload.php",
        data={"token": token, "filearea": "draft", "itemid": draft_id},
        files={"file_1": (filename, content, mime_type)},
        timeout=60,
    )
    upload_r.raise_for_status()

    try:
        upload_result = upload_r.json()
    except ValueError:
        raise RuntimeError(
            "Moodle upload.php returned a non-JSON response: "
            + upload_r.text[:1000]
        )

    logger.info("Moodle upload.php response: %s", upload_result)

    if isinstance(upload_result, dict) and "exception" in upload_result:
        raise RuntimeError(f"Moodle draft upload failed: {upload_result}")

    uploaded = False
    if isinstance(upload_result, list):
        for item in upload_result:
            if not isinstance(item, dict):
                continue
            returned_filename = item.get("filename", "")
            logger.info("Moodle draft contains uploaded file: %s", returned_filename)
            if returned_filename == filename:
                uploaded = True

    if not uploaded:
        raise RuntimeError(
            f"Moodle did not confirm upload of '{filename}'. "
            f"Response: {upload_result}"
        )

    logger.info("Successfully uploaded '%s' into draft %s", filename, draft_id)

    # 3. Preserve existing Folder form fields
    availability = fields.get("availabilityconditionsjson", "")
    if availability:
        try:
            json.loads(availability)
        except json.JSONDecodeError:
            logger.warning("Invalid availabilityconditionsjson; resetting it.")
            fields["availabilityconditionsjson"] = ""

    fields["files"] = str(draft_id)
    fields["submitbutton"] = "Save and return to course"
    fields.pop("cancel", None)

    sesskey = fields.get("sesskey")
    if not sesskey:
        raise RuntimeError(
            "Could not find Moodle sesskey in Folder edit form."
        )

    # 4. Submit the Folder form
    post_url = (
        f"{MOODLE_URL}/course/modedit.php"
        f"?update={folder_cmid}&return=1&sr=0&sesskey={sesskey}"
    )
    logger.info("Saving Moodle Folder: cmid=%s draft=%s", folder_cmid, draft_id)
    save_r = _admin_session.post(
        post_url, data=fields, allow_redirects=True, timeout=30
    )
    logger.info(
        "Folder save response: status=%s url=%s", save_r.status_code, save_r.url
    )

    # 5. Check HTTP response
    if save_r.status_code >= 400:
        logger.error("Moodle Folder save returned HTTP %s", save_r.status_code)
        logger.error("Response body:\n%s", save_r.text[:3000])
        return False

    # 6. Make sure Moodle left the edit page and detect errors
    if "modedit.php" in save_r.url:
        title = re.search(r"<title>([^<]+)</title>", save_r.text)
        errors = re.findall(
            r'<span[^>]*class="[^"]*error[^"]*"[^>]*>([^<]+)</span>|'
            r'<div[^>]*class="[^"]*error[^"]*"[^>]*>\s*([^<]{3,})',
            save_r.text,
            re.IGNORECASE,
        )
        err_msgs = [
            next(g for g in e if g and len(g.strip()) > 2)
            for e in errors
            if any(e)
        ]
        err_msgs = [m.strip() for m in err_msgs if m.strip()][:10]
        req_errors = re.findall(r"id_error_([^\"'<\s]+)", save_r.text)[:10]
        logger.error(
            "Moodle remained on modedit.php after save. "
            "Title: %s, Validation errors: %s, Required fields: %s",
            title.group(1) if title else "?",
            err_msgs,
            req_errors,
        )
        logger.error("Moodle response body:\n%s", save_r.text[:3000])
        return False

    # 7. Verify the generated file appears in the Folder
    folder_view_url = f"{MOODLE_URL}/mod/folder/view.php?id={folder_cmid}"
    logger.info("Verifying generated file in Moodle Folder: %s", folder_view_url)
    verify_r = _admin_session.get(folder_view_url, timeout=20)
    verify_r.raise_for_status()

    if filename not in verify_r.text:
        logger.error(
            "Folder was saved, but '%s' was NOT found on the Moodle Folder page.",
            filename,
        )
        logger.error("Folder page URL: %s", verify_r.url)
        return False

    logger.info(
        "SUCCESS: '%s' is now present in Moodle Folder cmid=%s",
        filename,
        folder_cmid,
    )
    return True


# ---------------------------------------------------------------------------
# Create a Moodle quiz with MCQ questions
# ---------------------------------------------------------------------------

def _get_course_quiz_modules(course_id: int) -> list[dict]:
    """Fetch all quiz course modules across sections of a course."""
    sections = moodle_api("core_course_get_contents", {"courseid": course_id})
    quizzes: list[dict] = []
    if not isinstance(sections, list):
        return quizzes
    for sec in sections:
        if not isinstance(sec, dict):
            continue
        sec_num = sec.get("section")
        for mod in sec.get("modules", []) or []:
            if isinstance(mod, dict) and mod.get("modname") == "quiz" and mod.get("id"):
                quizzes.append({
                    "cmid": int(mod["id"]),
                    "instance": int(mod.get("instance") or 0),
                    "contextid": int(mod.get("contextid") or 0),
                    "idnumber": str(mod.get("idnumber") or ""),
                    "section": sec_num,
                })
    return quizzes


def _identify_created_quiz(
    course_id: int,
    section_num: int,
    before_cmids: set[int],
    cmidnumber: str,
    redirect_url: str,
) -> tuple[int, int, int]:
    """
    Reliably identify the newly created quiz (cmid, quiz_id, contextid) without
    ever grabbing an unrelated pre-existing quiz link from course HTML.
    """
    after_quizzes = _get_course_quiz_modules(course_id)

    # 1. Exact idnumber match (strongest signal when Moodle stores cmidnumber)
    if cmidnumber:
        for q in after_quizzes:
            if q["idnumber"] == cmidnumber and q["contextid"] and q["instance"]:
                return q["cmid"], q["instance"], q["contextid"]

    # 2. Direct redirect URL match (/mod/quiz/view.php?id=<cmid>)
    url_m = re.search(r"mod/quiz/view\.php\?id=(\d+)", redirect_url or "")
    if url_m:
        target_cmid = int(url_m.group(1))
        for q in after_quizzes:
            if q["cmid"] == target_cmid and q["contextid"] and q["instance"]:
                return q["cmid"], q["instance"], q["contextid"]

    # 3. Diff of quiz cmids before vs after form submission (preferring target section)
    new_quizzes = [q for q in after_quizzes if q["cmid"] not in before_cmids]
    same_section_new = [q for q in new_quizzes if q.get("section") == section_num]
    candidates = same_section_new or new_quizzes
    if len(candidates) == 1 and candidates[0]["contextid"] and candidates[0]["instance"]:
        q = candidates[0]
        return q["cmid"], q["instance"], q["contextid"]
    if len(candidates) > 1:
        # Take highest cmid (most recently inserted auto-increment row)
        q = max(candidates, key=lambda x: x["cmid"])
        if q["contextid"] and q["instance"]:
            return q["cmid"], q["instance"], q["contextid"]

    # 4. Fallback via core_course_get_course_module when redirect URL had cmid
    if url_m:
        target_cmid = int(url_m.group(1))
        cm_info = moodle_api("core_course_get_course_module", {"cmid": target_cmid})
        quiz_id = int(cm_info["cm"]["instance"])
        for q in after_quizzes:
            if q["cmid"] == target_cmid and q["contextid"]:
                return target_cmid, quiz_id, q["contextid"]

    raise RuntimeError(
        "Could not reliably identify newly created quiz module in course contents"
    )


def create_moodle_quiz(
    course_id: int, section_num: int, mcq_list: list[dict]
) -> int:
    """
    Create a Moodle quiz activity and add MCQ questions via the PHP helper.

    Args:
        course_id: Moodle course ID.
        section_num: The section NUMBER (0-indexed).
        mcq_list: List of validated MCQ dicts (optionally enriched with qversion_id).

    Returns:
        The newly created quiz cmid.
    """
    if not mcq_list:
        raise ValueError("Cannot create Moodle quiz with empty mcq_list")

    ensure_admin_login()

    # Snapshot existing quizzes BEFORE creating the new quiz so we can diff reliably
    before_quizzes = _get_course_quiz_modules(course_id)
    before_cmids = {q["cmid"] for q in before_quizzes}

    form_url = (
        f"{MOODLE_URL}/course/modedit.php"
        f"?add=quiz&type=&course={course_id}&section={section_num}"
        f"&return=0&sr=0"
    )
    form_r = _admin_session.get(form_url, timeout=20)
    form_r.raise_for_status()
    fields = parse_form(form_r.text)

    sesskey = fields.get("sesskey", "")
    avail = fields.get("availabilityconditionsjson", "")
    logger.info(
        "Quiz form: sesskey=%s module=%s availjson=%s",
        sesskey,
        fields.get("module", "?"),
        avail[:120],
    )

    if avail:
        try:
            json.loads(avail)
        except json.JSONDecodeError:
            fields["availabilityconditionsjson"] = ""

    intro_draft = upload_draft(
        "intro.html", b"Auto-generated by StudyQuest AI.", "text/html"
    )

    cmidnumber = f"sqai_{uuid.uuid4().hex[:12]}"
    if "cmidnumber" in fields:
        fields["cmidnumber"] = cmidnumber

    fields["name"] = "AI Generated Quiz"
    fields["introeditor[text]"] = "<p>Auto-generated by StudyQuest AI.</p>"
    fields["introeditor[format]"] = "1"
    fields["introeditor[itemid]"] = str(intro_draft)
    fields["completionpassgrade"] = "0"
    fields["timeopen[enabled]"] = "0"
    fields["timeclose[enabled]"] = "0"
    fields["preferredbehaviour"] = "deferredfeedback"
    # Step 9A: enforce post-submission review without exposing answers/correctness during attempts.
    review_fields = (
        "attempt",
        "correctness",
        "maxmarks",
        "marks",
        "specificfeedback",
        "generalfeedback",
        "rightanswer",
        "overallfeedback",
    )
    fields["attemptduring"] = "1"
    for rfield in review_fields:
        if rfield != "attempt":
            fields.pop(f"{rfield}during", None)
        fields[f"{rfield}immediately"] = "1"
        fields[f"{rfield}open"] = "1"
        fields[f"{rfield}closed"] = "1"
    fields["submitbutton"] = "Save and return to course"
    fields.pop("submitbutton2", None)
    fields.pop("cancel", None)

    post_url = (
        f"{MOODLE_URL}/course/modedit.php"
        f"?add=quiz&type=&course={course_id}&section={section_num}"
        f"&return=0&sr=0&sesskey={sesskey}"
    )

    logger.info("POSTing quiz form (%d fields) to %s", len(fields), post_url)
    submit_r = _admin_session.post(
        post_url, data=fields, allow_redirects=True, timeout=30
    )
    logger.info(
        "Quiz submit: status=%s url=%s", submit_r.status_code, submit_r.url
    )

    if submit_r.status_code == 404:
        submit_r.raise_for_status()

    if "modedit" in submit_r.url or submit_r.status_code not in (200, 303):
        title = re.search(r"<title>([^<]+)</title>", submit_r.text)
        errors = re.findall(
            r'<span[^>]*class="[^"]*error[^"]*"[^>]*>([^<]+)</span>|'
            r'<div[^>]*class="[^"]*error[^"]*"[^>]*>\s*([^<]{3,})',
            submit_r.text,
            re.IGNORECASE,
        )
        err_msgs = [
            next(g for g in e if g and len(g.strip()) > 2)
            for e in errors
            if any(e)
        ]
        err_msgs = [m.strip() for m in err_msgs if m.strip()][:10]
        req_errors = re.findall(r"id_error_([^\"'<\s]+)", submit_r.text)[:10]
        logger.error(
            "Quiz submit failed.\nTitle: %s\nValidation errors: %s\n"
            "Required fields: %s\nbody[3000:6000]:\n%s",
            title.group(1) if title else "?",
            err_msgs,
            req_errors,
            submit_r.text[3000:6000],
        )
        raise RuntimeError(
            f"Quiz form bounced back. Validation errors: {err_msgs} "
            f"Required: {req_errors}"
        )

    quiz_cmid, quiz_id, ctx_id = _identify_created_quiz(
        course_id=course_id,
        section_num=section_num,
        before_cmids=before_cmids,
        cmidnumber=cmidnumber if "cmidnumber" in fields else "",
        redirect_url=submit_r.url,
    )
    logger.info("Identified newly created quiz cmid=%s quiz_id=%s ctx_id=%s", quiz_cmid, quiz_id, ctx_id)

    # Call PHP helper to create/reuse questions via Moodle's internal API
    token = get_admin_token()
    php_url = f"{MOODLE_URL}/local/studyquestai/create_quiz_questions.php"
    payload = {
        "token": token,
        "quiz_id": quiz_id,
        "quiz_cmid": quiz_cmid,
        "course_id": course_id,
        "context_id": ctx_id,
        "questions": mcq_list,
    }
    logger.info(
        "Calling PHP question helper: %s (quiz_id=%s ctx_id=%s)",
        php_url,
        quiz_id,
        ctx_id,
    )
    php_r = _token_session.post(php_url, json=payload, timeout=60)
    try:
        php_result = php_r.json()
    except ValueError:
        php_r.raise_for_status()
        raise RuntimeError(f"PHP question helper returned non-JSON: {php_r.text[:300]}")

    if php_r.status_code >= 400 or php_result.get("status") != "ok":
        raise RuntimeError(
            f"PHP question helper error (HTTP {php_r.status_code}): {php_result.get('error')}"
        )

    q_ids = php_result.get("question_ids", [])
    logger.info(
        "All %d questions added via PHP helper (created=%s reused=%s). IDs: %s",
        len(q_ids),
        php_result.get("created_count"),
        php_result.get("reused_count"),
        q_ids,
    )
    return quiz_cmid
