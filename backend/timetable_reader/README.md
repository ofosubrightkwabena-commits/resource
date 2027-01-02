# Timetable reader

The backend is PHP, so it can't use `python_client.py` directly. `app.py` (based on
`example_flask.py`) keeps one `TimetableClient` running and lets PHP call it on this
computer (127.0.0.1). PHP's side is `backend/shared/reader.php`.

```
Browser ──► PHP backend ──(127.0.0.1, READER_KEY)──► app.py + python_client.py ──(token)──► Space
```

| File | What it is |
|---|---|
| `python_client.py` | The tested client, copied unchanged. Don't edit it. |
| `app.py` | The small Flask app PHP talks to. |
| `.env` | Settings: `TIMETABLE_SPACE`, `TIMETABLE_HF_TOKEN`, `READER_KEY`, `READER_PORT`. Git-ignored; created from `.env.example`. |
| `wiuc-timetable-reader.service` | Start-on-boot file for systemd. |

## Set up (once, and again after pulling changes)

```bash
sudo bash backend/setup/reader_setup.sh
```

It creates `.venv` and installs `requirements.txt`, creates `.env` with a random
`READER_KEY`, and installs the `wiuc-timetable-reader` service. The service starts now and
on every boot, and restarts itself if it crashes.

Then add your token to `backend/timetable_reader/.env` (`TIMETABLE_HF_TOKEN=hf_...`) and
restart it:

```bash
sudo systemctl restart wiuc-timetable-reader
php backend/admin_backend/bin/reader.php health
php backend/admin_backend/bin/reader.php try screenshot.png    # one real screenshot
```

## Day to day

| Task | Command |
|---|---|
| Status | `sudo systemctl status wiuc-timetable-reader` |
| Logs | `sudo journalctl -u wiuc-timetable-reader -n 100` |
| Restart (after editing `.env`) | `sudo systemctl restart wiuc-timetable-reader` |
| Stop starting on boot | `sudo systemctl disable --now wiuc-timetable-reader` |

Keep it at **one** gunicorn worker: the client keeps jobs in memory. Every real screenshot
uses the daily GPU quota (about 35 a day), so test with a few, not loops.
