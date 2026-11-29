"""
PDF text extraction and chunking for StudyQuest AI.

Capabilities:
  - Page-aware text extraction preserving page numbers.
  - Noise cleaning (headers, footers, excessive whitespace) without
    removing meaningful content.
  - Splitting large documents into overlapping chunks with source page
    references.
  - Graceful handling of empty, corrupt, and image-only (scanned) PDFs.
"""

from __future__ import annotations

import re
import logging
from dataclasses import dataclass, field

import fitz  # PyMuPDF

logger = logging.getLogger("studyquest.pdf")


# ---------------------------------------------------------------------------
# Data structures
# ---------------------------------------------------------------------------

@dataclass
class PageText:
    """Text extracted from a single PDF page."""
    page_num: int          # 1-indexed page number
    text: str              # cleaned text for this page


@dataclass
class TextChunk:
    """A chunk of text spanning one or more pages."""
    text: str
    pages: list[int] = field(default_factory=list)   # 1-indexed page numbers
    chunk_index: int = 0


# ---------------------------------------------------------------------------
# Legacy API (unchanged — used by generation_service today)
# ---------------------------------------------------------------------------

def extract_pdf_text(pdf_bytes: bytes) -> str:
    """
    Extract all text from a PDF binary blob.

    This is the **original** function used by the generation pipeline.
    It now delegates to the page-aware extractor but returns the same
    flat string to avoid breaking existing callers.

    Args:
        pdf_bytes: Raw PDF file content.

    Returns:
        Concatenated text from every page.
    """
    pages = extract_pages(pdf_bytes)
    return "\n".join(p.text for p in pages)


# ---------------------------------------------------------------------------
# Page-aware extraction
# ---------------------------------------------------------------------------

def extract_pages(pdf_bytes: bytes) -> list[PageText]:
    """
    Extract text from each page, preserving page numbers.

    Args:
        pdf_bytes: Raw PDF file content.

    Returns:
        A list of PageText objects (one per page that contains text).

    Raises:
        ValueError: If the bytes cannot be opened as a PDF.
    """
    try:
        doc = fitz.open(stream=pdf_bytes, filetype="pdf")
    except Exception as exc:
        raise ValueError(f"Cannot open PDF: {exc}") from exc

    if doc.page_count == 0:
        doc.close()
        logger.warning("PDF has zero pages")
        return []

    pages: list[PageText] = []
    empty_count = 0

    for i, page in enumerate(doc):
        raw = page.get_text()
        cleaned = _clean_page_text(raw)
        if cleaned.strip():
            pages.append(PageText(page_num=i + 1, text=cleaned))
        else:
            empty_count += 1

    doc.close()

    if empty_count > 0:
        logger.info(
            "PDF: %d pages total, %d with text, %d empty/image-only",
            empty_count + len(pages),
            len(pages),
            empty_count,
        )

    if not pages:
        logger.warning(
            "No text extracted from any page. "
            "The PDF may be image-only (scanned). OCR is not supported."
        )

    return pages


# ---------------------------------------------------------------------------
# Text cleaning
# ---------------------------------------------------------------------------

_NOISE_PATTERNS = [
    # Page numbers in various forms: "Page 3", "- 3 -", "3 / 10", standalone
    # digits on a line by themselves
    re.compile(r"^\s*[-–—]?\s*\d{1,4}\s*[-–—]?\s*$", re.MULTILINE),
    re.compile(r"^\s*[Pp]age\s+\d+\s*(of\s+\d+)?\s*$", re.MULTILINE),
    re.compile(r"^\s*\d{1,4}\s*/\s*\d{1,4}\s*$", re.MULTILINE),
    # Common header/footer boilerplate
    re.compile(r"^\s*(confidential(\s*[-–—:]\s*draft)?|draft|do not distribute)\s*$",
               re.MULTILINE | re.IGNORECASE),
]

# Collapse 3+ blank lines into 2
_EXCESS_BLANKS = re.compile(r"\n{3,}")

# Collapse runs of spaces/tabs (but not newlines)
_EXCESS_SPACES = re.compile(r"[^\S\n]{2,}")


def _clean_page_text(raw: str) -> str:
    """
    Remove extraction noise from a single page's raw text.

    Removes:
      - Standalone page numbers.
      - Common header/footer boilerplate.
      - Excessive whitespace.

    Preserves:
      - All meaningful text, bullet points, formulas, tables.
    """
    text = raw

    for pat in _NOISE_PATTERNS:
        text = pat.sub("", text)

    text = _EXCESS_SPACES.sub(" ", text)
    text = _EXCESS_BLANKS.sub("\n\n", text)
    text = text.strip()

    return text


# ---------------------------------------------------------------------------
# Chunking
# ---------------------------------------------------------------------------

# Defaults — can be overridden per-call
DEFAULT_CHUNK_SIZE = 3000      # characters
DEFAULT_CHUNK_OVERLAP = 300    # characters of overlap between chunks


def chunk_pages(
    pages: list[PageText],
    chunk_size: int = DEFAULT_CHUNK_SIZE,
    overlap: int = DEFAULT_CHUNK_OVERLAP,
) -> list[TextChunk]:
    """
    Split extracted pages into overlapping text chunks.

    The algorithm concatenates page texts (keeping track of page
    boundaries), then splits into chunks of approximately `chunk_size`
    characters with `overlap` characters repeated between consecutive
    chunks.  Each chunk records which pages contributed to it.

    Args:
        pages: Output of extract_pages().
        chunk_size: Target chunk size in characters.
        overlap: Number of overlapping characters between chunks.

    Returns:
        A list of TextChunk objects.  Returns a single chunk (possibly
        empty) if the total text is shorter than chunk_size.
    """
    if not pages:
        return [TextChunk(text="", pages=[], chunk_index=0)]

    # Build a flat string and a parallel array mapping char-offset → page_num
    parts: list[str] = []
    char_to_page: list[int] = []

    for p in pages:
        segment = p.text + "\n\n"
        parts.append(segment)
        char_to_page.extend([p.page_num] * len(segment))

    full_text = "".join(parts)

    # If everything fits in one chunk, return it
    if len(full_text) <= chunk_size:
        all_pages = sorted({p.page_num for p in pages})
        return [TextChunk(text=full_text.strip(), pages=all_pages, chunk_index=0)]

    # Sliding-window chunking
    chunks: list[TextChunk] = []
    start = 0
    idx = 0

    while start < len(full_text):
        end = min(start + chunk_size, len(full_text))

        # Try to break at a paragraph or sentence boundary
        if end < len(full_text):
            # Look for the last paragraph break within the chunk
            last_para = full_text.rfind("\n\n", start, end)
            if last_para > start + chunk_size // 3:
                end = last_para + 2  # include the double newline
            else:
                # Fall back to last sentence boundary
                last_period = full_text.rfind(". ", start, end)
                if last_period > start + chunk_size // 3:
                    end = last_period + 2

        chunk_text = full_text[start:end].strip()
        chunk_pages_set = set(char_to_page[start:end])

        if chunk_text:
            chunks.append(
                TextChunk(
                    text=chunk_text,
                    pages=sorted(chunk_pages_set),
                    chunk_index=idx,
                )
            )
            idx += 1

        # Advance: if we consumed the whole remaining text, stop.
        # Otherwise step forward by (end - overlap) so consecutive
        # chunks share `overlap` characters.
        if end >= len(full_text):
            break
        next_start = end - overlap
        start = max(next_start, start + 1)

    logger.info(
        "Chunked %d chars into %d chunks (size=%d, overlap=%d)",
        len(full_text),
        len(chunks),
        chunk_size,
        overlap,
    )

    return chunks


# ---------------------------------------------------------------------------
# High-level convenience
# ---------------------------------------------------------------------------

def extract_and_chunk(
    pdf_bytes: bytes,
    chunk_size: int = DEFAULT_CHUNK_SIZE,
    overlap: int = DEFAULT_CHUNK_OVERLAP,
) -> list[TextChunk]:
    """
    One-shot: extract pages → clean → chunk.

    Args:
        pdf_bytes: Raw PDF content.
        chunk_size: Target chunk size in characters.
        overlap: Overlap between consecutive chunks.

    Returns:
        A list of TextChunk objects ready for LLM consumption.
    """
    pages = extract_pages(pdf_bytes)
    return chunk_pages(pages, chunk_size=chunk_size, overlap=overlap)
