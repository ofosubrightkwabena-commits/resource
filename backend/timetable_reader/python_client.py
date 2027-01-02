"""Call the timetable extractor (Hugging Face ZeroGPU Space) from your backend: Flask, FastAPI,
Django..., on any host or on your own computer.

Settings (environment variables, e.g. in a .env file locally or in your host's settings):
  TIMETABLE_SPACE      the Space, e.g. kay-username/timetable-extractor-gpu
  TIMETABLE_HF_TOKEN   a Hugging Face token that can read the (private) Space. Its account's free
                       ZeroGPU time (5 minutes a day) pays for the GPU.

Two ways to use it:

  Background jobs (recommended for a web app: no request stays open)
      client = TimetableClient()
      token = client.submit(image_bytes, "timetable.png")   # returns at once
      ...later, e.g. when the browser polls your backend...
      info = client.check(token)
      # {"status": "queued" | "running" | "done" | "error" | "cancelled" | "lost", ...}
      # done -> info["result"]; error -> info["error"] (info["quota"] is True when the daily GPU
      # time is used up); lost -> this backend restarted (or the job is over an hour old), so
      # submit the image again. client.cancel(token) stops following a job.
      if info["status"] == "done": timetable = info["result"]

  Waiting (scripts)
      result = client.extract(image_bytes)
      results = client.extract_many([(bytes1, "a.png"), (bytes2, "b.png")])

Jobs are kept in this process's memory: run your backend as ONE process (gunicorn's default of one
worker is fine; add threads with --threads 8 if you like).

Requires: gradio_client
"""
from __future__ import annotations

import os
import tempfile
import threading
import time
import uuid

from gradio_client import Client, handle_file
from gradio_client.utils import Status

JOB_TTL = 3600   # seconds a finished result stays available to check()
QUEUED = {Status.STARTING, Status.JOINING_QUEUE, Status.IN_QUEUE, Status.SENDING_DATA}


class SpaceUnavailable(RuntimeError):
    """The Space could not be reached: it may be waking up (a few minutes) or restarting."""


def describe_error(exc: BaseException) -> dict:
    msg = str(exc) or type(exc).__name__
    quota = "quota" in msg.lower()
    if quota:
        msg = "Today's free GPU time is used up. " + msg
    return {"status": "error", "error": msg, "quota": quota}


class TimetableClient:
    def __init__(self, space: str | None = None, hf_token: str | None = None):
        self.space = space or os.environ.get("TIMETABLE_SPACE", "")
        self.token = hf_token or os.environ.get("TIMETABLE_HF_TOKEN") or os.environ.get("HF_TOKEN")
        if not self.space:
            raise ValueError("Set TIMETABLE_SPACE (e.g. yourname/timetable-extractor-gpu).")
        self._client: Client | None = None
        self._lock = threading.Lock()
        self.jobs: dict[str, dict] = {}

    def _gradio(self) -> Client:
        with self._lock:
            if self._client is None:
                try:
                    self._client = Client(self.space, token=self.token, verbose=False,
                                          analytics_enabled=False, download_files=False)
                except Exception as e:
                    raise SpaceUnavailable(f"Could not reach the Space {self.space}: {e}") from e
            return self._client

    # ------------------------------------------------------------------ background jobs
    def submit(self, image_bytes: bytes, filename: str = "timetable.png") -> str:
        """Queue one image. Returns a token for check(); fast."""
        self._forget_old()
        suffix = os.path.splitext(filename)[1] or ".png"
        fd, path = tempfile.mkstemp(suffix=suffix, prefix="timetable-")
        with os.fdopen(fd, "wb") as f:
            f.write(image_bytes)
        try:
            job = self._gradio().submit(handle_file(path), api_name="/extract")
        except Exception:
            os.unlink(path)
            self._client = None          # reconnect next time (the Space may have restarted)
            raise
        token = uuid.uuid4().hex
        self.jobs[token] = {"job": job, "filename": filename, "created": time.time(), "path": path}
        return token

    def check(self, token: str) -> dict:
        entry = self.jobs.get(token)
        if not entry:
            return {"status": "lost", "detail": "Unknown job: this backend restarted, or the result "
                                                "is over an hour old. Submit the image again."}
        job = entry["job"]
        info = {"filename": entry["filename"]}
        st = job.status()
        if st.code == Status.CANCELLED or job.cancelled():
            # check the status first: a cancelled job counts as done but never gets a result
            self._finished(entry)
            return {**info, "status": "cancelled"}
        if job.done():
            self._finished(entry)
            try:
                exc = job.exception(timeout=10)
                if exc:
                    return {**info, **describe_error(exc)}
                return {**info, "status": "done", "result": job.result(timeout=10)}
            except Exception as e:   # e.g. the connection to the Space broke
                return {**info, **describe_error(e)}
        if st.code in QUEUED:
            eta = st.eta if st.eta is not None else None
            return {**info, "status": "queued", "position": st.rank or 0,
                    "estimated_seconds": round(eta) if eta else None}
        if st.code == Status.QUEUE_FULL:
            return {**info, "status": "error", "error": "The Space is busy (queue full). Try again shortly.",
                    "quota": False}
        return {**info, "status": "running"}

    def cancel(self, token: str) -> dict:
        entry = self.jobs.get(token)
        if entry:
            entry["job"].cancel()
        return self.check(token)

    @staticmethod
    def _finished(entry: dict):
        entry.setdefault("finished", time.time())
        path = entry.pop("path", None)        # the temporary copy of the upload is no longer needed
        if path and os.path.exists(path):
            os.unlink(path)

    def _forget_old(self):
        now = time.time()
        for t, e in list(self.jobs.items()):
            if not e.get("finished") and now - e["created"] > JOB_TTL:
                self._finished(e)               # never checked again: tidy up anyway
            if e.get("finished") and now - e["finished"] > JOB_TTL:
                del self.jobs[t]

    # ------------------------------------------------------------------ waiting helpers
    def extract_many(self, images: list[tuple[bytes, str]], timeout: float = 900) -> list[dict]:
        """All results, in the same order; a failed image gives {"error": ..., "quota": ...}."""
        tokens = [self.submit(b, n) for b, n in images]
        deadline = time.time() + timeout
        results: list[dict | None] = [None] * len(tokens)
        while any(r is None for r in results):
            if time.time() > deadline:
                raise TimeoutError("Timed out waiting for the timetable results.")
            for i, tok in enumerate(tokens):
                if results[i] is None:
                    info = self.check(tok)
                    if info["status"] == "done":
                        results[i] = info["result"]
                    elif info["status"] in ("error", "cancelled", "lost"):
                        results[i] = {"error": info.get("error", info["status"]), "quota": info.get("quota", False)}
            time.sleep(1)
        return results

    def extract(self, image_bytes: bytes, filename: str = "timetable.png", timeout: float = 900) -> dict:
        """One image -> {"timetable": [...], "warnings": [...], "meta": {...}}."""
        r = self.extract_many([(image_bytes, filename)], timeout)[0]
        if "error" in r and "timetable" not in r:
            raise RuntimeError(r["error"])
        return r

    def parse_html(self, html: str) -> dict:
        """Timetable page HTML -> same JSON, from the rule-based parser (no GPU time used).
        A Python backend can also skip the Space: copy html_parser.py and ttformat.py next to your
        code and call html_parser.parse_timetable_html(html) directly."""
        return self._gradio().predict(html, api_name="/parse_html")


# Older one-call helpers, kept so existing code keeps working.
def extract_timetable(image_bytes: bytes, filename: str = "timetable.png") -> dict:
    return TimetableClient().extract(image_bytes, filename)


def parse_timetable_html(html: str) -> dict:
    return TimetableClient().parse_html(html)


if __name__ == "__main__":
    import json
    import sys
    c = TimetableClient()
    out = c.extract_many([(open(f, "rb").read(), os.path.basename(f)) for f in sys.argv[1:]])
    print(json.dumps(out if len(out) > 1 else out[0], indent=2))
