# StudyQuest AI

**A Moodle plugin that brings AI-generated study notes and practice quizzes directly inside your LMS — no tab-switching, no copy-pasting.**

Built as a graduation project at FLAME University (B.Sc., School of Computing and Data Sciences, 2026).

---

## What It Does

StudyQuest AI is a Moodle local plugin backed by a Python/Flask AI service. When a professor enables the feature for a course topic, the system automatically reads the uploaded PDF and generates:

- **AI Study Notes** — structured explanations, examples, and memory tips written by Gemini 2.5 Flash
- **10-question Multiple Choice Quiz** — created in structured JSON and injected directly into Moodle as a native quiz activity

Students see an opt-in screen when they visit an AI-enabled topic. They choose whether to access the AI content, and can change their mind at any time.

Professors get a toggle switch per topic, a preview of generated content before students see it, and an **analytics dashboard** showing:
- Average quiz scores by topic (sorted lowest → highest)
- Individual student scores across all AI-enabled topics over time

---

## Research Questions

> **RQ1:** How does the convenience of AI-integrated learning assistance, embedded within an existing LMS, affect student engagement with studying material compared to using external AI tools?

> **RQ2:** How does providing professors with an integrated analytics dashboard affect their ability to monitor and respond to student learning patterns?

The study involved **19 semi-structured interviews** (15 students + 4 professors) and **15 survey responses** at FLAME University.

**Key finding:** Both students and professors trusted AI content more when it was clearly derived from specific course material rather than from general internet knowledge — referred to in the report as the *grounding effect*.

---

## Repository Structure

```
studyquest-ai/
├── moodle_plugin/
│   └── local/studyquestai/       # Moodle local plugin (PHP)
│       ├── lib.php               # Hook callbacks (opt-in UI injection)
│       ├── ajax_optin.php        # Student opt-in/out handler
│       ├── ajax_toggle.php       # Professor enable/disable toggle
│       ├── analytics.php         # Analytics dashboard
│       ├── create_quiz_questions.php
│       ├── db/                   # Install, events, hooks, tasks
│       ├── classes/
│       │   ├── event/observer.php
│       │   └── task/sync_data.php
│       └── lang/en/              # Language strings
│
├── ai_backend/
│   ├── app.py                    # Flask API (Gemini 2.5 Flash integration)
│   ├── Dockerfile
│   └── requirements.txt
│
├── docker-compose.yml            # Full stack: Moodle + MariaDB + AI backend
│
└── report/                       # LaTeX source for the graduation report
    ├── main.tex
    ├── 2-mainmatter/chapters/    # Chapters 1–7
    ├── 2-mainmatter/appendices/  # Interview transcriptions
    ├── images/                   # Screenshots and charts
    └── references.bib
```

---

## Tech Stack

| Layer | Technology |
|---|---|
| LMS | Moodle 4.x |
| Plugin | PHP (Moodle local plugin API) |
| AI Backend | Python 3.11, Flask |
| AI Model | Google Gemini 2.5 Flash |
| Database | MariaDB |
| Containerisation | Docker + Docker Compose |
| Report | LaTeX (FLAME University dissertation template) |

---

## Running Locally

### Prerequisites
- Docker and Docker Compose
- A Google Gemini API key ([get one free](https://aistudio.google.com/))

### Setup

1. Clone the repo:
   ```bash
   git clone https://github.com/kritirai7/studyquest-ai.git
   cd studyquest-ai
   ```

2. Create a `.env` file in the root:
   ```env
   GEMINI_API_KEY=your_gemini_api_key_here
   MOODLE_USER=admin
   MOODLE_PASS=your_moodle_admin_password
   ```

3. Start the stack:
   ```bash
   docker compose up -d
   ```

4. Open Moodle at `http://localhost:8080` and complete the installation wizard.

5. Install the plugin by copying `moodle_plugin/local/studyquestai/` into your Moodle's `local/` directory, then visiting **Site Administration → Notifications**.

---

## How It Works

```
Professor uploads PDF to Moodle topic
          ↓
Professor enables AI toggle for that topic
          ↓
Plugin sends PDF to AI backend via REST API
          ↓
Gemini 2.5 Flash generates:
  • Structured study notes (HTML)
  • 10 MCQs in JSON format
          ↓
Notes stored in Moodle DB
Quiz injected as native Moodle quiz activity
          ↓
Student visits topic → sees opt-in screen
          ↓
Student accepts → views notes + attempts quiz
          ↓
Results appear in professor analytics dashboard
```

---

## Compilation of the Report

The `report/` folder contains the full LaTeX source. To compile:

```bash
cd report
tectonic main.tex      # downloads packages automatically
```

Or import directly into [Overleaf](https://www.overleaf.com) via **New Project → Upload Project**.

---

## Author

**Kriti Rai**  
B.Sc., School of Computing and Data Sciences  
FLAME University, Pune — April 2026  
Supervisor: Professor Chiranjoy Chattopadhyay
