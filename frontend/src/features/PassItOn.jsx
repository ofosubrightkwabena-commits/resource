import { useCallback, useEffect, useState } from "react";
import { apiRequest } from "../services/api";
import "../styles/passiton.css";

const TIME = /^\s*\d{1,2}[:.]\d{2}\s*$/;
const EMPTY = { hall: "", day: "", start_time: "", end_time: "", course_code: "", note: "" };

function redirectIfSignedOut(error) {
  if (error?.status === 401) {
    window.location.replace("/public/userin.html");
    return true;
  }
  return false;
}

// "2026-12-27T10:02:00+00:00" -> "27 Dec 2026"
function formatDate(iso) {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? "" : d.toLocaleDateString(undefined, { day: "numeric", month: "short", year: "numeric" });
}

// The rep types the lecture as it appears in their timetable; the server checks it's theirs.
function PassOnForm({ onPassed }) {
  const [fields, setFields] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  const update = (name) => (event) => {
    setFields((previous) => ({ ...previous, [name]: event.target.value }));
    setError("");
    setSuccess("");
  };

  function validate() {
    if (!fields.hall.trim() || !fields.day.trim() || !fields.start_time.trim() || !fields.end_time.trim() || !fields.course_code.trim()) {
      return "Fill in the hall, day, start time, end time and course code of the lecture you're passing on.";
    }
    if (!TIME.test(fields.start_time) || !TIME.test(fields.end_time)) {
      return "Enter the times as hours and minutes, e.g. 08:00 or 13:30.";
    }
    return null;
  }

  async function handleSubmit(event) {
    event.preventDefault();
    const problem = validate();
    if (problem) {
      setError(problem);
      return;
    }
    setBusy(true);
    setError("");
    setSuccess("");
    try {
      const data = await apiRequest("pass-on", {
        method: "POST",
        body: {
          hall: fields.hall.trim(),
          day: fields.day.trim(),
          start_time: fields.start_time.trim(),
          end_time: fields.end_time.trim(),
          course_code: fields.course_code.trim(),
          note: fields.note.trim() || null,
        },
      });
      const r = data.release;
      setFields(EMPTY);
      setSuccess(
        `Passed on. ${r.hall_name} on ${r.day_name}s ${r.start_time}–${r.end_time} is now listed in Browse Halls for other reps to book.`
      );
      onPassed();
    } catch (err) {
      if (redirectIfSignedOut(err)) return;
      setError(err.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="pio-card pio-form" onSubmit={handleSubmit} noValidate aria-labelledby="pio-form-title">
      <div className="pio-form-head">
        <h2 id="pio-form-title">Pass on a lecture slot</h2>
        <p>Enter the lecture exactly as it appears in your class timetable.</p>
      </div>

      <div className="pio-grid">
        <label className="pio-field">
          <span>Hall</span>
          <input type="text" maxLength={100} placeholder="e.g. 2ND FLOOR HALL A" autoCapitalize="characters" spellCheck={false}
            value={fields.hall} onChange={update("hall")} disabled={busy} required />
        </label>
        <label className="pio-field">
          <span>Day</span>
          <input type="text" maxLength={20} placeholder="e.g. Monday"
            value={fields.day} onChange={update("day")} disabled={busy} required />
        </label>
        <label className="pio-field">
          <span>Start time</span>
          <input type="text" maxLength={10} placeholder="e.g. 13:00" inputMode="numeric"
            value={fields.start_time} onChange={update("start_time")} disabled={busy} required />
        </label>
        <label className="pio-field">
          <span>End time</span>
          <input type="text" maxLength={10} placeholder="e.g. 15:00" inputMode="numeric"
            value={fields.end_time} onChange={update("end_time")} disabled={busy} required />
        </label>
        <label className="pio-field">
          <span>Course code</span>
          <input type="text" maxLength={50} placeholder="e.g. CSC 301" autoCapitalize="characters" spellCheck={false}
            value={fields.course_code} onChange={update("course_code")} disabled={busy} required />
        </label>
        <label className="pio-field pio-field--wide">
          <span>Note <em>(optional)</em></span>
          <input type="text" maxLength={255} placeholder="e.g. Lecture moved to Thursday 10:00"
            value={fields.note} onChange={update("note")} disabled={busy} />
        </label>
      </div>

      <p className="pio-hint">
        The hall is freed every week at this time until you reclaim it, as long as no other class has a
        lecture there then. Other reps book it the normal way.
      </p>

      {error && <p className="pio-message pio-message--error" role="alert">{error}</p>}
      {success && <p className="pio-message pio-message--success" role="status">{success}</p>}

      <div className="pio-actions">
        <button type="submit" className="pio-button pio-button--primary" disabled={busy}>
          {busy ? "Passing on…" : "Pass it on"}
        </button>
      </div>
    </form>
  );
}

function ReleaseCard({ release, onReclaimed }) {
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function reclaim() {
    setBusy(true);
    setError("");
    try {
      const data = await apiRequest("reclaim", { method: "POST", body: { release_id: release.id } });
      onReclaimed(
        data.booked_today
          ? `Reclaimed. ${release.hall_name} is booked by another rep today, so it's your class's again from tomorrow.`
          : `Reclaimed. ${release.hall_name} on ${release.day_name}s ${release.start_time}–${release.end_time} is your class's again.`
      );
    } catch (err) {
      if (redirectIfSignedOut(err)) return;
      setError(err.message);
      setBusy(false);
    }
  }

  return (
    <li className="pio-card pio-release">
      <div className="pio-release-top">
        <div className="pio-release-main">
          <p className="pio-eyebrow">{release.block_name} · {release.course_code}</p>
          <h3>{release.day_name}s · {release.start_time}–{release.end_time}</h3>
          <p className="pio-release-hall">{release.hall_name}</p>
          {release.note && <p className="pio-release-note">{release.note}</p>}
          <p className="pio-release-date">Passed on {formatDate(release.released_at)}</p>
          {release.booked_today && <p className="pio-release-booked">Booked by another rep today.</p>}
        </div>
        <span className="pio-chip">PASSED ON</span>
      </div>

      {error && <p className="pio-message pio-message--error" role="alert">{error}</p>}

      {confirming ? (
        <div className="pio-confirm" role="group" aria-label="Confirm reclaim">
          <p>
            Reclaim this lecture? {release.hall_name} on {release.day_name}s {release.start_time}–{release.end_time} will
            be blocked for your class again and removed from Browse Halls.
          </p>
          <div className="pio-actions">
            <button type="button" className="pio-button pio-button--quiet" onClick={() => setConfirming(false)} disabled={busy}>
              Keep it passed on
            </button>
            <button type="button" className="pio-button pio-button--primary" onClick={reclaim} disabled={busy}>
              {busy ? "Reclaiming…" : "Yes, reclaim"}
            </button>
          </div>
        </div>
      ) : (
        <div className="pio-actions">
          <button type="button" className="pio-button pio-button--quiet" onClick={() => setConfirming(true)}>
            Reclaim
          </button>
        </div>
      )}
    </li>
  );
}

function PassItOn() {
  const [releases, setReleases] = useState([]);
  const [status, setStatus] = useState("loading"); // loading | ready | error
  const [errorMessage, setErrorMessage] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(() => {
    apiRequest("my-releases").then(
      (data) => {
        setReleases(data.releases);
        setStatus("ready");
      },
      (error) => {
        if (redirectIfSignedOut(error)) return;
        setErrorMessage(error.message);
        setStatus("error");
      }
    );
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <main className="pio-page">
      <header className="pio-header">
        <h1>Pass it on</h1>
        <p>
          Has your class moved a lecture to another day or time? Give up the old slot so other reps can
          book the hall, and reclaim it whenever you need it back.
        </p>
      </header>

      <PassOnForm onPassed={() => { setNotice(""); load(); }} />

      <section className="pio-list-section" aria-labelledby="pio-list-title">
        <h2 id="pio-list-title">Your passed-on lectures {status === "ready" && `(${releases.length})`}</h2>

        {notice && <p className="pio-message pio-message--success" role="status">{notice}</p>}

        {status === "loading" ? (
          <p className="pio-empty" role="status">Loading…</p>
        ) : status === "error" ? (
          <div className="pio-message pio-message--error" role="alert">
            Couldn't load your passed-on lectures. {errorMessage}{" "}
            <button type="button" className="pio-text-action" onClick={load}>TRY AGAIN</button>
          </div>
        ) : releases.length === 0 ? (
          <p className="pio-empty">You haven't passed on any lectures.</p>
        ) : (
          <ul className="pio-list">
            {releases.map((release) => (
              <ReleaseCard
                key={release.id}
                release={release}
                onReclaimed={(message) => {
                  setNotice(message);
                  load();
                }}
              />
            ))}
          </ul>
        )}
      </section>
    </main>
  );
}

export default PassItOn;
