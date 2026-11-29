"""
Study notes generation for StudyQuest AI.
"""

import logging
# from services.llm_service import generate_with_llm
from services.llm_service import generate_with_fallback
logger = logging.getLogger("studyquest.notes")


def generate_notes(pdf_text: str) -> str:
    """
    Generate comprehensive Markdown study notes from the extracted PDF text.

    Args:
        pdf_text: Plain text extracted from the student's PDF.

    Returns:
        Markdown-formatted study notes.
    """
    notes_prompt = f"""
You are an expert academic tutor creating comprehensive self-contained study notes.

A student reading these notes must fully understand the topic without needing to read the original document.

Structure the notes in Markdown using EXACTLY this section order for each major topic:

# [Document Title]

## Overview

A concise introduction to what this document covers and why it matters.

For each major concept or topic:

## [Topic Name]

### Technical Explanation

Precise, formal definition and explanation using correct domain terminology.

Include relevant formulas, classifications, or technical details as bullet points.

### Conceptual Explanation

Explain the same concept in plain, simple language.

Include at least one concrete real-world analogy or everyday example.

### Illustrative Examples

Two or three specific worked examples or case studies based on the document.

### Memory Aid

A mnemonic, acronym, vivid analogy, or memorable trick.

---

End with:

## Summary

A concise recap of all key concepts covered as bullet points.

Use **bold** for key terms.

Return ONLY Markdown.

Here is the document:

{pdf_text}
"""

    logger.info("Generating notes…")
    # notes_md = generate_with_llm(notes_prompt)
    notes_md = generate_with_fallback(notes_prompt)
    logger.info("Notes generated successfully: %d characters", len(notes_md))
    return notes_md
