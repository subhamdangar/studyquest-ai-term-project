"""
Markdown-to-PDF conversion using reportlab.
"""

import io
import re

from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.lib.units import cm
from reportlab.lib import colors
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, HRFlowable


def markdown_to_pdf(md_text: str) -> bytes:
    """Convert markdown text to PDF bytes using reportlab."""
    buf = io.BytesIO()
    doc = SimpleDocTemplate(
        buf,
        pagesize=A4,
        leftMargin=2 * cm,
        rightMargin=2 * cm,
        topMargin=2 * cm,
        bottomMargin=2 * cm,
    )
    styles = getSampleStyleSheet()

    h1 = ParagraphStyle(
        "H1",
        parent=styles["Heading1"],
        fontSize=18,
        spaceAfter=10,
        textColor=colors.HexColor("#1a237e"),
    )
    h2 = ParagraphStyle(
        "H2",
        parent=styles["Heading2"],
        fontSize=14,
        spaceAfter=6,
        textColor=colors.HexColor("#283593"),
        spaceBefore=12,
    )
    body = ParagraphStyle(
        "Body", parent=styles["Normal"], fontSize=11, leading=16, spaceAfter=4
    )
    bold_style = ParagraphStyle(
        "Bold", parent=body, fontName="Helvetica-Bold"
    )
    bullet = ParagraphStyle(
        "Bullet", parent=body, leftIndent=20, spaceAfter=3
    )

    story = []
    for line in md_text.splitlines():
        stripped = line.strip()
        if not stripped:
            story.append(Spacer(1, 6))
            continue
        if stripped.startswith("# "):
            story.append(Paragraph(stripped[2:], h1))
            story.append(
                HRFlowable(
                    width="100%",
                    thickness=1,
                    color=colors.HexColor("#1a237e"),
                    spaceAfter=8,
                )
            )
        elif stripped.startswith("## "):
            story.append(Paragraph(stripped[3:], h2))
        elif stripped.startswith("### "):
            story.append(Paragraph(stripped[4:], bold_style))
        elif stripped.startswith(("- ", "* ")):
            text = stripped[2:]
            text = re.sub(r"\*\*(.+?)\*\*", r"<b>\1</b>", text)
            story.append(Paragraph("• " + text, bullet))
        else:
            text = re.sub(r"\*\*(.+?)\*\*", r"<b>\1</b>", stripped)
            story.append(Paragraph(text, body))

    doc.build(story)
    return buf.getvalue()
