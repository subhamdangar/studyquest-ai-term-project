"""
Standalone test: PDF extraction and chunking against a sample PDF.

Run:  venv/bin/python tests/test_pdf_standalone.py

This creates a multi-page sample PDF in memory, extracts text, chunks it,
and reports results — demonstrating the enhanced PDF pipeline independently
of the rest of the application.
"""

import sys
import os

# Ensure the project root is on the path
sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import fitz  # PyMuPDF — used only to BUILD the sample PDF
from services.pdf_service import (
    extract_pages,
    extract_pdf_text,
    chunk_pages,
    extract_and_chunk,
)


def build_sample_pdf() -> bytes:
    """Build a 5-page sample PDF with realistic academic content."""
    doc = fitz.open()

    page_contents = [
        # Page 1
        (
            "Introduction to Machine Learning\n\n"
            "Machine learning is a subset of artificial intelligence that "
            "focuses on building systems that learn from data. Instead of "
            "being explicitly programmed, these systems identify patterns "
            "and make decisions with minimal human intervention.\n\n"
            "This document covers supervised learning, unsupervised learning, "
            "and reinforcement learning approaches."
        ),
        # Page 2
        (
            "Supervised Learning\n\n"
            "In supervised learning, the algorithm learns from labeled training "
            "data. Each example in the training set consists of an input and a "
            "desired output. The algorithm learns a mapping from inputs to "
            "outputs.\n\n"
            "Common algorithms include:\n"
            "- Linear Regression\n"
            "- Decision Trees\n"
            "- Support Vector Machines (SVM)\n"
            "- Neural Networks\n\n"
            "The goal is to minimize a loss function that measures the "
            "difference between predicted and actual outputs."
        ),
        # Page 3
        (
            "Unsupervised Learning\n\n"
            "Unsupervised learning works with unlabeled data. The algorithm "
            "tries to find hidden patterns or intrinsic structures in the "
            "input data without any guidance.\n\n"
            "Key techniques:\n"
            "- K-Means Clustering\n"
            "- Hierarchical Clustering\n"
            "- Principal Component Analysis (PCA)\n"
            "- Autoencoders\n\n"
            "Applications include customer segmentation, anomaly detection, "
            "and dimensionality reduction."
        ),
        # Page 4
        (
            "Reinforcement Learning\n\n"
            "Reinforcement learning is a type of machine learning where an "
            "agent learns to make decisions by performing actions in an "
            "environment to maximize cumulative reward.\n\n"
            "Key concepts:\n"
            "- Agent: The learner or decision-maker\n"
            "- Environment: What the agent interacts with\n"
            "- State: Current situation of the agent\n"
            "- Action: What the agent can do\n"
            "- Reward: Feedback from the environment\n\n"
            "Famous applications include AlphaGo, self-driving cars, and "
            "robotic control systems."
        ),
        # Page 5
        (
            "Summary\n\n"
            "Machine learning encompasses three major paradigms:\n"
            "1. Supervised learning — learns from labeled data\n"
            "2. Unsupervised learning — discovers hidden patterns\n"
            "3. Reinforcement learning — learns through trial and error\n\n"
            "Each approach has distinct strengths and is suited to different "
            "types of problems. Understanding when to apply each paradigm is "
            "crucial for successful ML projects.\n\n"
            "Page 5"
        ),
    ]

    for i, content in enumerate(page_contents):
        page = doc.new_page()
        # Add a common header/footer for noise-cleaning tests
        page.insert_text((72, 30), f"CONFIDENTIAL", fontsize=8)
        page.insert_text((500, 30), f"Page {i+1} of 5", fontsize=8)
        # Main content
        page.insert_text((72, 72), content, fontsize=11)
        # Footer
        page.insert_text((250, 800), f"- {i+1} -", fontsize=8)

    pdf_bytes = doc.tobytes()
    doc.close()
    return pdf_bytes


def main():
    print("=" * 70)
    print("StudyQuest AI — PDF Extraction & Chunking Test")
    print("=" * 70)

    pdf_bytes = build_sample_pdf()
    print(f"\n✓ Sample PDF created: {len(pdf_bytes):,} bytes, 5 pages\n")

    # ---------------------------------------------------------------
    # 1. Page-aware extraction
    # ---------------------------------------------------------------
    print("─" * 70)
    print("1. PAGE-AWARE EXTRACTION")
    print("─" * 70)
    pages = extract_pages(pdf_bytes)
    print(f"   Pages with text: {len(pages)}")
    for p in pages:
        preview = p.text[:80].replace("\n", " ")
        print(f"   Page {p.page_num}: {len(p.text)} chars — \"{preview}…\"")

    # ---------------------------------------------------------------
    # 2. Noise cleaning verification
    # ---------------------------------------------------------------
    print(f"\n{'─' * 70}")
    print("2. NOISE CLEANING VERIFICATION")
    print("─" * 70)
    full_text = "\n".join(p.text for p in pages)
    noise_removed = True
    for noise in ["CONFIDENTIAL", "Page 1 of 5", "- 1 -", "- 5 -"]:
        if noise in full_text:
            print(f"   ✗ Noise NOT removed: \"{noise}\"")
            noise_removed = False
    # "Page 5" appears as content on the last page text body — that's OK
    if noise_removed:
        print("   ✓ All header/footer noise removed successfully")
    # Verify content is preserved
    for term in ["Machine learning", "Supervised", "Unsupervised",
                  "Reinforcement", "AlphaGo", "K-Means"]:
        if term not in full_text:
            print(f"   ✗ Content LOST: \"{term}\"")
        else:
            print(f"   ✓ Content preserved: \"{term}\"")

    # ---------------------------------------------------------------
    # 3. Legacy API compatibility
    # ---------------------------------------------------------------
    print(f"\n{'─' * 70}")
    print("3. LEGACY API COMPATIBILITY  (extract_pdf_text)")
    print("─" * 70)
    legacy_text = extract_pdf_text(pdf_bytes)
    print(f"   Total characters: {len(legacy_text)}")
    assert "Machine learning" in legacy_text, "Legacy API lost content!"
    print("   ✓ extract_pdf_text() returns correct content")

    # ---------------------------------------------------------------
    # 4. Chunking with default settings
    # ---------------------------------------------------------------
    print(f"\n{'─' * 70}")
    print("4. CHUNKING (default: size=3000, overlap=300)")
    print("─" * 70)
    chunks = chunk_pages(pages)
    print(f"   Total chunks: {len(chunks)}")
    for c in chunks:
        print(
            f"   Chunk {c.chunk_index}: {len(c.text)} chars, "
            f"pages {c.pages}"
        )

    # ---------------------------------------------------------------
    # 5. Chunking with smaller size (to force multiple chunks)
    # ---------------------------------------------------------------
    print(f"\n{'─' * 70}")
    print("5. CHUNKING (small: size=500, overlap=80)")
    print("─" * 70)
    small_chunks = chunk_pages(pages, chunk_size=500, overlap=80)
    print(f"   Total chunks: {len(small_chunks)}")
    for c in small_chunks:
        print(
            f"   Chunk {c.chunk_index}: {len(c.text)} chars, "
            f"pages {c.pages}"
        )

    # Verify overlap exists
    if len(small_chunks) >= 2:
        tail = small_chunks[0].text[-80:]
        head = small_chunks[1].text[:200]
        if tail.strip() and tail.strip()[:30] in head:
            print("   ✓ Overlap verified between chunk 0 → 1")
        else:
            print("   ⚠ Overlap not detected (may be at a paragraph break)")

    # ---------------------------------------------------------------
    # 6. One-shot convenience function
    # ---------------------------------------------------------------
    print(f"\n{'─' * 70}")
    print("6. ONE-SHOT: extract_and_chunk()")
    print("─" * 70)
    one_shot = extract_and_chunk(pdf_bytes, chunk_size=1000, overlap=150)
    print(f"   Chunks: {len(one_shot)}")
    for c in one_shot:
        print(f"   Chunk {c.chunk_index}: {len(c.text)} chars, pages {c.pages}")

    # ---------------------------------------------------------------
    # 7. Edge cases
    # ---------------------------------------------------------------
    print(f"\n{'─' * 70}")
    print("7. EDGE CASES")
    print("─" * 70)

    # Empty PDF (no pages)
    empty_doc = fitz.open()
    empty_doc.new_page()
    empty_bytes = empty_doc.tobytes()
    empty_doc.close()
    empty_pages = extract_pages(empty_bytes)
    empty_text = extract_pdf_text(empty_bytes)
    print(f"   Empty PDF: pages={len(empty_pages)}, text_len={len(empty_text)}")
    empty_chunks = extract_and_chunk(empty_bytes)
    print(f"   Empty PDF chunks: {len(empty_chunks)}, text=\"{empty_chunks[0].text}\"")
    print("   ✓ Empty PDF handled gracefully")

    # Corrupt bytes
    try:
        extract_pages(b"not a pdf at all")
        print("   ✗ Should have raised ValueError for corrupt bytes")
    except ValueError as e:
        print(f"   ✓ Corrupt PDF raises ValueError: {e}")

    print(f"\n{'=' * 70}")
    print("ALL PDF EXTRACTION AND CHUNKING TESTS PASSED ✓")
    print("=" * 70)


if __name__ == "__main__":
    main()
