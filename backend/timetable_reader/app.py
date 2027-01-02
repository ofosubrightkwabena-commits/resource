"""Timetable reader for the WIUC Campus Resource Finder.

Our backend is PHP, so it can't import python_client.py. This small Flask app (based on
example_flask.py) keeps ONE TimetableClient running and lets PHP use it over localhost:

  GET  /health          -> {"ok": true, "configured": true|false}
  POST /jobs            form field "image" (one screenshot) -> 202 {"token"}
  GET  /jobs/<token>    -> client.check(token): {"status": queued|running|done|error|cancelled|lost, ...}
  POST /parse-html      JSON {"html": "..."} -> {"result"}   one class's timetable page
  POST /parse-school-html  JSON {"html": "..."} -> {"result": {"groups": [{name, timetable, warnings}]}}
                        the whole school's timetable (FET export: one table per class group)

Both HTML routes use html_parser.py / ttformat.py from the Space, copied here and run on
this computer: no Hugging Face call, no GPU time (they need beautifulsoup4).

Settings are in the .env file next to this one (git-ignored):
  TIMETABLE_SPACE, TIMETABLE_HF_TOKEN   read by python_client.py
  READER_KEY                            PHP sends it in the X-Reader-Key header
  READER_PORT                           default 8765

Run as one process (the client keeps jobs in memory), listening on this computer only:
  .venv/bin/gunicorn app:app --workers 1 --threads 8 --bind 127.0.0.1:8765
"""
import hmac
import os

from dotenv import load_dotenv
from flask import Flask, jsonify, request

load_dotenv(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".env"))

from bs4 import BeautifulSoup  # noqa: E402
from html_parser import parse_timetable_html  # noqa: E402
from python_client import TimetableClient  # noqa: E402  (after the settings are loaded)

app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 15 * 1024 * 1024   # the README's limit per screenshot
client = TimetableClient()
READER_KEY = os.environ.get("READER_KEY", "")
TRY_LATER = "The timetable reader can't reach the extractor right now. Try again in a few minutes."


def configured():
    return bool(os.environ.get("TIMETABLE_SPACE") and os.environ.get("TIMETABLE_HF_TOKEN"))


@app.before_request
def check_key():
    if request.path == "/health":
        return None
    given = request.headers.get("X-Reader-Key", "")
    if not READER_KEY or not hmac.compare_digest(given.encode(), READER_KEY.encode()):
        return jsonify(error="Not allowed."), 401
    return None


@app.get("/health")
def health():
    return jsonify(ok=True, configured=configured())


@app.post("/jobs")
def upload():
    f = request.files.get("image")
    if f is None:
        return jsonify(error="Send the screenshot in the form field 'image'."), 400
    if not configured():
        return jsonify(error=TRY_LATER), 503
    try:
        token = client.submit(f.read(), f.filename or "timetable.png")
    except Exception as e:   # SpaceUnavailable, or the Space restarted
        app.logger.warning("submit failed: %s", e)
        return jsonify(error=TRY_LATER), 503
    return jsonify(token=token), 202


@app.get("/jobs/<token>")
def status(token):
    info = client.check(token)
    keep = ("status", "position", "estimated_seconds", "result", "error", "quota", "filename")
    return jsonify({k: info[k] for k in keep if k in info})


def html_from_request():
    html = (request.get_json(silent=True) or {}).get("html")
    return html if isinstance(html, str) and html.strip() else None


@app.post("/parse-html")
def parse_html():
    html = html_from_request()
    if html is None:
        return jsonify(error="Send the page's HTML as {\"html\": \"...\"}."), 400
    try:
        return jsonify(result=parse_timetable_html(html))
    except Exception as e:
        app.logger.warning("parse_html failed: %s", e)
        return jsonify(error="The page couldn't be read."), 422


# The FET export names each class group in its table's caption:
#   <caption><span class="institution">…</span><br /><span class="name">100L-BACOMM</span></caption>
def group_name(table, number):
    caption = table.find("caption")
    if caption is not None:
        span = caption.find("span", class_="name")
        text = (span or caption).get_text(" ", strip=True)
        if text:
            return text
    return f"Class {number}"


@app.post("/parse-school-html")
def parse_school_html():
    html = html_from_request()
    if html is None:
        return jsonify(error="Send the page's HTML as {\"html\": \"...\"}."), 400
    try:
        soup = BeautifulSoup(html, "html.parser")
        groups = []
        for number, table in enumerate(soup.find_all("table"), start=1):
            if table.find_parent("table") is not None:
                continue
            result = parse_timetable_html(str(table))
            if not result["timetable"] and any(w.startswith("No timetable table") for w in result["warnings"]):
                continue   # not a timetable grid
            groups.append({"name": group_name(table, number), **result})
        return jsonify(result={"groups": groups})
    except Exception as e:
        app.logger.warning("parse_school_html failed: %s", e)
        return jsonify(error="The page couldn't be read."), 422


@app.errorhandler(413)
def too_large(_e):
    return jsonify(error="The file is too large."), 413
