import { useCallback, useEffect, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import { apiRequest } from "../services/api";
import '../styles/browsehalls.css';

const DAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"]; // day numbers 1..5
const REFRESH_MS = 60_000;

// What each period status from GET /free-halls looks like.
const SLOT_LOOK = {
  available: { label: "RESERVE", tone: "available" },
  mine:      { label: "YOURS",   tone: "mine" },
  booked:    { label: "TAKEN",   tone: "taken" },
  closed:    { label: "CLOSED",  tone: "locked" },
  not_open:  { label: "OPENS",   tone: "locked" },   // before today's bookings open (06:00)
  free:      { label: "FREE",    tone: "free" },
};

// 1 = Monday ... 5 = Friday; weekends show Monday.
function weekdayToday() {
  const day = new Date().getDay(); // 0 = Sunday
  return day >= 1 && day <= 5 ? day : 1;
}

function BuildingIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M4 20V5.5L12 2l8 3.5V20M2 20h20M8 8h1m-1 4h1m-1 4h1m6-8h1m-1 4h1m-1 4h1M11 20v-4h2v4" />
    </svg>
  );
}

function CalendarIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <rect x="3.5" y="5" width="17" height="16" rx="2" />
      <path d="M7.5 3v4M16.5 3v4M3.5 9h17m-12 5 2.2 2.2 4.8-4.8" />
    </svg>
  );
}

function FilterIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M4 7h10m4 0h2M4 17h2m4 0h10M14 4v6M8 14v6" />
    </svg>
  );
}

// One free period of a hall: a "Reserve" button when it can be booked, otherwise a status chip.
function Slot({ period, limitReached, opensAt, onReserve }) {
  const look = SLOT_LOOK[period.status] ?? SLOT_LOOK.free;
  const chip = period.status === "not_open" ? `OPENS ${opensAt}` : look.label;
  const time = `${period.start_time}–${period.end_time}`;

  if (period.status === "available") {
    return (
      <li>
        <button
          type="button"
          className="bh-slot bh-slot--available"
          onClick={onReserve}
          disabled={limitReached}
          title={limitReached ? "You've reached today's booking limit" : undefined}
          aria-label={`Reserve ${period.label}, ${time}`}
        >
          <span className="bh-slot-time">{time}</span>
          <span className="bh-slot-label">
            {period.label}
            {period.released && <span className="bh-slot-tag" title="A rep passed this lecture slot on">RELEASED</span>}
          </span>
          <span className="bh-slot-chip">{look.label}</span>
        </button>
      </li>
    );
  }

  return (
    <li className={`bh-slot bh-slot--${look.tone}`}>
      <span className="bh-slot-time">{time}</span>
      <span className="bh-slot-label">
        {period.label}
        {period.released && <span className="bh-slot-tag" title="A rep passed this lecture slot on">RELEASED</span>}
      </span>
      <span className="bh-slot-chip">{chip}</span>
    </li>
  );
}

function HallCard({ hall, limitReached, opensAt, onReserve }) {
  return (
    <article className="bh-hall" aria-labelledby={`hall-${hall.hall_id}`}>
      <header className="bh-hall-head">
        <div>
          <p className="bh-hall-code">{hall.block}</p>
          <h2 id={`hall-${hall.hall_id}`}>{hall.name}</h2>
        </div>
        {hall.is_verified && (
          <div className="bh-hall-meta">
            <span className="bh-hall-verified">VERIFIED</span>
          </div>
        )}
      </header>
      <ul className="bh-slots" aria-label={`Free periods in ${hall.name}`}>
        {hall.periods.map((period) => (
          <Slot
            key={period.period_id}
            period={period}
            limitReached={limitReached}
            opensAt={opensAt}
            onReserve={() => onReserve(hall, period)}
          />
        ))}
      </ul>
    </article>
  );
}

// Confirm a reservation: the course (typed by the rep, required) and an optional purpose.
function BookingDialog({ target, onClose, onBooked, onFailed }) {
  const [courseCode, setCourseCode] = useState("");
  const [courseTitle, setCourseTitle] = useState("");
  const [purpose, setPurpose] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const dialogRef = useRef(null);
  const busyRef = useRef(false);
  const onCloseRef = useRef(onClose);

  useEffect(() => {
    onCloseRef.current = onClose;
  }, [onClose]);

  // Focus the dialog, close on Escape, give focus back afterwards.
  useEffect(() => {
    const previous = document.activeElement;
    dialogRef.current?.querySelector("input, button")?.focus();
    const onKey = (event) => {
      if (event.key === "Escape" && !busyRef.current) onCloseRef.current();
    };
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("keydown", onKey);
      if (previous instanceof HTMLElement) previous.focus();
    };
  }, []);

  async function handleSubmit(event) {
    event.preventDefault();
    if (!courseCode.trim() || !courseTitle.trim()) {
      setError("Enter the course code and course title you're booking for.");
      return;
    }
    setBusy(true);
    busyRef.current = true;
    setError("");
    try {
      const data = await apiRequest("book", {
        method: "POST",
        body: {
          hall_id: target.hall.hall_id,
          period_id: target.period.period_id,
          course_code: courseCode.trim(),
          course_title: courseTitle.trim(),
          purpose: purpose.trim() || null,
        },
      });
      onBooked(data.booking);
    } catch (err) {
      if (err.status === 401) {
        window.location.replace("/public/userin.html");
        return;
      }
      setError(err.message);
      setBusy(false);
      busyRef.current = false;
      onFailed(); // the slot may have just been taken: refresh the list behind the dialog
    }
  }

  const { hall, period } = target;
  return (
    <div className="bh-overlay" role="presentation">
      <div className="bh-overlay-backdrop" onClick={busy ? undefined : onClose} />
      <section
        ref={dialogRef}
        className="bh-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="bh-dialog-title"
      >
        <header className="bh-dialog-head">
          <p className="bh-hall-code">{hall.block} · TODAY</p>
          <h2 id="bh-dialog-title">Reserve {hall.name}</h2>
          <p className="bh-dialog-time">
            {period.label} · {period.start_time}–{period.end_time}
          </p>
        </header>

        <form className="bh-dialog-form" onSubmit={handleSubmit}>
          <div className="bh-field-row">
            <label className="bh-field bh-field--code">
              <span>Course code</span>
              <input
                type="text"
                required
                maxLength={20}
                autoCapitalize="characters"
                spellCheck={false}
                placeholder="e.g. CSC 201"
                value={courseCode}
                onChange={(event) => setCourseCode(event.target.value)}
                disabled={busy}
              />
            </label>
            <label className="bh-field">
              <span>Course title</span>
              <input
                type="text"
                required
                maxLength={150}
                placeholder="e.g. Data Structures and Algorithms"
                value={courseTitle}
                onChange={(event) => setCourseTitle(event.target.value)}
                disabled={busy}
              />
            </label>
          </div>
          <label className="bh-field">
            <span>Purpose <em>(optional)</em></span>
            <input
              type="text"
              maxLength={255}
              placeholder="e.g. Make-up lecture"
              value={purpose}
              onChange={(event) => setPurpose(event.target.value)}
              disabled={busy}
            />
          </label>

          <p className="bh-dialog-rule">
            When your class begins, press <strong>Start lecture</strong> on your Dashboard
            (it opens 5 minutes before the start). If it hasn't started 30 minutes after
            the start time, an administrator may release the hall.
          </p>

          {error && <p className="bh-message bh-message--error" role="alert">{error}</p>}

          <div className="bh-dialog-actions">
            <button type="button" className="bh-button bh-button--quiet" onClick={onClose} disabled={busy}>
              Cancel
            </button>
            <button type="submit" className="bh-button bh-button--primary" disabled={busy}>
              {busy ? "Reserving…" : "Confirm reservation"}
            </button>
          </div>
        </form>
      </section>
    </div>
  );
}

function BrowseHalls() {
  const navigate = useNavigate();
  const [selectedDay, setSelectedDay] = useState(weekdayToday);
  const [filterVisible, setFilterVisible] = useState(true);
  const [data, setData] = useState(null);
  const [status, setStatus] = useState("loading"); // loading | ready | error | stale
  const [errorMessage, setErrorMessage] = useState("");
  const [target, setTarget] = useState(null); // { hall, period } being reserved
  const [booked, setBooked] = useState(null); // last successful booking

  const load = useCallback((day) => {
    apiRequest(`free-halls?day=${day}`).then(
      (result) => {
        setData(result);
        setStatus("ready");
      },
      (error) => {
        if (error.status === 401) {
          window.location.replace("/public/userin.html");
          return;
        }
        setErrorMessage(error.message);
        setStatus((previous) => (previous === "ready" || previous === "stale" ? "stale" : "error"));
      }
    );
  }, []);

  useEffect(() => {
    load(selectedDay);
    const timer = setInterval(() => load(selectedDay), REFRESH_MS);
    const onVisible = () => {
      if (document.visibilityState === "visible") load(selectedDay);
    };
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      clearInterval(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [load, selectedDay]);

  function chooseDay(dayNumber) {
    if (dayNumber === selectedDay) return; // already showing it (setting "loading" would never clear)
    setSelectedDay(dayNumber);
    setStatus("loading");
  }

  function openReservation(hall, period) {
    setBooked(null);
    setTarget({ hall, period });
  }

  function handleBooked(booking) {
    setTarget(null);
    setBooked(booking);
    load(selectedDay);
  }

  const today = data?.today ?? weekdayToday();
  const isToday = selectedDay === today;
  const stats = data?.statistics;
  const used = data?.my_bookings_today ?? 0;
  const max = data?.max_bookings_per_day ?? 2;
  const limitReached = used >= max;
  const opensAt = data?.bookings_open_at ?? "06:00";
  const bookingsOpen = data?.bookings_open ?? true;
  // false until the admin calculates free halls for the semester: only passed-on lectures are listed
  const freeHallsReady = data?.free_halls_ready ?? true;
  const halls = data?.day === selectedDay ? data.halls : [];
  const loading = status === "loading";

  return (
    <main className="browse-halls-page">
      <section className="browse-halls-intro" aria-labelledby="browse-halls-title">
        <div className="browse-halls-heading">
          <div className="browse-halls-copy">
            <p className="browse-halls-eyebrow">CAMPUS RESOURCE DIRECTORY</p>
            <h1 id="browse-halls-title">Available Lecture Halls</h1>
            <p className="browse-halls-description">
              Free periods in every lecture hall, worked out from the uploaded
              timetables. Halls can be reserved for today only, from 06:00: pick an
              available period to lock in a reservation.
            </p>
          </div>

          <div className="browse-halls-statistics" aria-label="Hall availability summary">
            <article className="browse-halls-stat-card">
              <span className="browse-halls-stat-icon browse-halls-stat-icon-navy">
                <BuildingIcon />
              </span>
              <span className="browse-halls-stat-copy">
                <span className="browse-halls-stat-label">VERIFIED HALLS</span>
                <strong>{stats ? `${stats.verified_halls} Verified Units` : "–"}</strong>
              </span>
            </article>

            <article className="browse-halls-stat-card">
              <span className="browse-halls-stat-icon browse-halls-stat-icon-green">
                <CalendarIcon />
              </span>
              <span className="browse-halls-stat-copy">
                <span className="browse-halls-stat-label">OPEN SLOTS TODAY</span>
                <strong className="browse-halls-open-count">
                  {stats ? `${stats.open_slots_today} Open ${stats.open_slots_today === 1 ? "Window" : "Windows"}` : "–"}
                </strong>
              </span>
            </article>
          </div>
        </div>

        <section className="browse-halls-filter-card" aria-label="Schedule filter">
          <div className="browse-halls-filter-top">
            <button
              type="button"
              className="browse-halls-filter-toggle"
              onClick={() => setFilterVisible((visible) => !visible)}
              aria-expanded={filterVisible}
              aria-controls="browse-halls-day-filter"
            >
              <FilterIcon />
              <span>Schedule Filter</span>
              <span className={`browse-halls-chevron ${filterVisible ? "is-open" : ""}`} aria-hidden="true">
                ›
              </span>
            </button>

            <div className="browse-halls-availability-note">
              <span className={isToday ? "browse-halls-live-dot" : "browse-halls-live-dot is-idle"} />
              <span>
                {!isToday
                  ? "VIEW ONLY: HALLS CAN BE RESERVED ON THE DAY ONLY"
                  : !bookingsOpen
                    ? `BOOKING FOR TODAY OPENS AT ${opensAt}`
                    : `AVAILABLE SLOTS (CLICK TO RESERVE) · ${used}/${max} BOOKINGS USED TODAY`}
              </span>
            </div>
          </div>

          {filterVisible && (
            <div className="browse-halls-day-filter" id="browse-halls-day-filter">
              <span className="browse-halls-day-label">DAY FILTER:</span>
              <div className="browse-halls-day-options" role="group" aria-label="Filter by day">
                {DAYS.map((day, index) => {
                  const dayNumber = index + 1;
                  const isSelected = selectedDay === dayNumber;
                  return (
                    <button
                      key={day}
                      type="button"
                      className={`browse-halls-day-button ${isSelected ? "is-selected" : ""}`}
                      onClick={() => chooseDay(dayNumber)}
                      aria-pressed={isSelected}
                    >
                      {isSelected && <span className="browse-halls-selected-dot" />}
                      {day}
                      {dayNumber === today && <span className="browse-halls-today-suffix">· Today</span>}
                    </button>
                  );
                })}
              </div>
            </div>
          )}
        </section>
      </section>

      {booked && (
        <div className="bh-message bh-message--success" role="status">
          <p>
            Reserved <strong>{booked.hall_name}</strong> ({booked.block_name}) for {booked.period_label} ({booked.start_time}–{booked.end_time}).
            Press Start lecture from {booked.start_opens_at}; if it hasn't started by {booked.overdue_at}, an
            administrator may release the hall.
          </p>
          <button type="button" className="bh-text-action" onClick={() => navigate("/bookings")}>
            VIEW MY BOOKINGS →
          </button>
        </div>
      )}

      {!freeHallsReady && (
        <div className="bh-message bh-message--info" role="status">
          <p>
            Free halls will be available once enough classes have uploaded their timetables. For now you can
            book lectures that other reps have passed on, on their day and at their times.
          </p>
        </div>
      )}

      {isToday && limitReached && !booked && (
        <div className="bh-message bh-message--info" role="status">
          <p>You've used both of today's bookings. Cancel one in My Bookings to reserve another hall.</p>
        </div>
      )}

      {(status === "error" || status === "stale") && (
        <div className="bh-message bh-message--error" role="alert">
          <p>
            {status === "stale" ? "Couldn't refresh the halls. " : "Couldn't load the halls. "}
            {errorMessage}
          </p>
          <button type="button" className="bh-text-action" onClick={() => load(selectedDay)}>
            TRY AGAIN
          </button>
        </div>
      )}

      <section className="bh-halls" aria-label={`Free halls on ${DAYS[selectedDay - 1]}`} aria-busy={loading}>
        {loading ? (
          <p className="bh-empty" role="status">Loading halls…</p>
        ) : status === "error" ? null : halls.length === 0 ? (
          <p className="bh-empty">
            {freeHallsReady
              ? `No free halls on ${DAYS[selectedDay - 1]}: every hall has a lecture in every period, or no timetables have been uploaded yet.`
              : `No passed-on lectures on ${DAYS[selectedDay - 1]}.`}
          </p>
        ) : (
          halls.map((hall) => (
            <HallCard
              key={hall.hall_id}
              hall={hall}
              limitReached={limitReached}
              opensAt={opensAt}
              onReserve={openReservation}
            />
          ))
        )}
      </section>

      {target && (
        <BookingDialog
          target={target}
          onClose={() => setTarget(null)}
          onBooked={handleBooked}
          onFailed={() => load(selectedDay)}
        />
      )}
    </main>
  );
}

export default BrowseHalls;
