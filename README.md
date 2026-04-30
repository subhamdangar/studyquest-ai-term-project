# StudyQuest AI: Evaluating Convenience of Integrated AI-Assisted Learning in Moodle

**DTSC484 — Graduation Project | FLAME University, 2026**

| | |
|---|---|
| **Student** | Kriti Rai |
| **Supervisor** | Professor Chiranjoy Chattopadhyay |
| **Department** | School of Computing and Data Sciences |
| **Degree** | Bachelor of Science |

---

## Project Overview

StudyQuest AI is a Moodle local plugin that generates AI-powered study notes and practice quizzes from professor-uploaded PDFs — delivered directly inside Moodle so students never need to leave the platform.

**The core research question:** Does embedding AI assistance inside the LMS increase student engagement compared to using external tools like ChatGPT?

Key features:
- Professor enables an AI toggle per course topic → plugin sends the PDF to a Python/Flask backend → Google Gemini 2.5 Flash generates structured study notes and a 10-question MCQ quiz → injected natively into Moodle
- Students see an opt-in screen and choose whether to access AI content
- Analytics dashboard shows professors topic-level quiz scores and individual student progress over time

---

## Repository Structure

```
DTSC484-Project-StudyQuestAI/
├── moodle_plugin/
│   └── local/studyquestai/       # Moodle local plugin (PHP)
│       ├── lib.php               # Hook callbacks — injects opt-in UI
│       ├── ajax_optin.php        # Student opt-in/out AJAX handler
│       ├── ajax_toggle.php       # Professor enable/disable toggle
│       ├── analytics.php         # Analytics dashboard page
│       ├── create_quiz_questions.php
│       ├── db/                   # Install, events, hooks, scheduled tasks
│       ├── classes/event/observer.php
│       ├── classes/task/sync_data.php
│       └── lang/en/              # Language strings
│
├── ai_backend/
│   ├── app.py                    # Flask REST API (Gemini integration)
│   ├── requirements.txt          # Python dependencies
│   └── Dockerfile
│
├── docker-compose.yml            # Full stack: Moodle + MariaDB + AI backend
│
└── report/                       # LaTeX source for the graduation report
    ├── main.tex
    ├── 2-mainmatter/chapters/    # Chapters 1–7
    ├── 2-mainmatter/appendices/  # Interview transcriptions
    ├── images/
    └── references.bib
```

---

## Setup Instructions

### Prerequisites
- [Docker Desktop](https://www.docker.com/products/docker-desktop/) installed and running
- A free [Google Gemini API key](https://aistudio.google.com/)

### Step 1 — Clone the repository
```bash
git clone https://github.com/kritirai7/DTSC484-Project-StudyQuestAI.git
cd DTSC484-Project-StudyQuestAI
```

### Step 2 — Create a `.env` file
Create a file named `.env` in the root directory with the following contents:
```env
GEMINI_API_KEY=your_gemini_api_key_here
MOODLE_USER=admin
MOODLE_PASS=your_chosen_admin_password
```

### Step 3 — Install Python dependencies (for local development only)
```bash
cd ai_backend
pip install -r requirements.txt
cd ..
```

### Step 4 — Start the full stack
```bash
docker compose up -d
```

This starts three containers:
- `moodle` — Moodle 4.x LMS on port 8080
- `mariadb` — MariaDB database
- `ai_backend` — Python/Flask AI service on port 5000

---

## Data Access

This project does not use a standalone dataset. All data is generated at runtime:

- **AI-generated content** — Study notes and quiz questions are generated live by the Gemini API from any PDF uploaded by a professor inside Moodle. No pre-existing dataset is needed.
- **Research data (interviews/surveys)** — The qualitative interview transcripts and survey responses used in the report are stored in `report/2-mainmatter/appendices/appn-transcriptions.tex` within this repository. Raw audio recordings are not included for participant privacy.
- **Quiz response data** — Stored in the Moodle database (MariaDB container) and visible through the analytics dashboard after running the system.

---

## Execution Guide

### Running the full application

1. Complete the setup steps above and run `docker compose up -d`
2. Open `http://localhost:8080` in your browser
3. Complete the Moodle installation wizard (use the admin credentials from your `.env`)
4. Install the plugin:
   - Copy `moodle_plugin/local/studyquestai/` into your Moodle container's `local/` directory, **or** zip the `studyquestai/` folder and install via **Site Administration → Plugins → Install plugins**
   - Visit **Site Administration → Notifications** to run the DB install
5. Create a course, upload a PDF to a topic, and enable the AI toggle
6. Log in as a student to see the opt-in screen, study notes, and quiz
7. View the analytics dashboard at `http://localhost:8080/local/studyquestai/analytics.php`

### Running the AI backend independently (without Docker)
```bash
cd ai_backend
export GEMINI_API_KEY=your_key_here
export MOODLE_URL=http://localhost:8080
export MOODLE_USER=admin
export MOODLE_PASS=your_password
python app.py
```

### Compiling the report (optional)
```bash
cd report
tectonic main.tex      # auto-downloads LaTeX packages
# Output: main.pdf
```
Or import the `report/` folder into [Overleaf](https://www.overleaf.com) via **New Project → Upload Project**.

---

## Tech Stack

| Layer | Technology |
|---|---|
| LMS | Moodle 4.x |
| Plugin language | PHP |
| AI backend | Python 3.11, Flask |
| AI model | Google Gemini 2.5 Flash |
| Database | MariaDB |
| Containerisation | Docker + Docker Compose |
| Report | LaTeX (FLAME University dissertation template) |
