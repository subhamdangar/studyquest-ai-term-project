"""Run the Step 12 KNN Moodle fixtures with a dedicated loopback-only mock backend.

From the project root: ai_backend/venv/bin/python ai_backend/tests/run_accounting_moodle.py
Requires the local KNN v1 reference bank and a synchronized runtime plugin.
"""
from pathlib import Path
import os
import select
import subprocess
import sys
import tempfile
import time
from urllib.request import urlopen

PROJECT = Path(__file__).resolve().parents[2]
PHP = os.getenv("MOODLE_PHP", "/opt/homebrew/opt/php@8.3/bin/php")
SCENARIOS = ("mixed","early","oversize","tokenlimit","recover","defer","validationdefer","reject","mismatch","unknown","badledger","nativefail")


def run(scenario):
    with tempfile.TemporaryDirectory(prefix="studyquest-mock-") as folder:
        control = Path(folder) / "scenario"
        control.write_text(scenario)
        command = [sys.executable, str(Path(__file__).with_name("accounting_stage_fixture.py")), "--serve", str(control)]
        server = subprocess.Popen(command, stdout=subprocess.PIPE, text=True)
        try:
            if not select.select([server.stdout], [], [], 40)[0]:
                raise RuntimeError("Mock backend startup timed out")
            port = int(server.stdout.readline())
            for _ in range(50):
                try:
                    with urlopen(f"http://127.0.0.1:{port}/fixture-identity",timeout=1) as response:
                        assert b'"mock_provider":true' in response.read()
                    break
                except OSError:
                    time.sleep(.1)
            else:
                raise RuntimeError("Mock backend identity unavailable")
            test = PROJECT.parent / "moodle/local/studyquestai/tests/adaptive_accounting_test.php"
            subprocess.run([PHP,str(test),scenario,str(port),str(control)],check=True)
        finally:
            server.terminate()
            server.wait(timeout=15)


if __name__=="__main__":
    for choice in sys.argv[1:] or SCENARIOS:
        if choice not in SCENARIOS:
            raise ValueError("Unknown fixture scenario")
        run(choice)
