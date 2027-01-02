import { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { apiRequest } from "../services/api";
import "../styles/mybookings.css";

const REFRESH_MS = 60_000;

// display_status from the API (backend/shared/booking_rules.php)
const STATUS = {
  scheduled:          { label: "BOOKED",         tone: "booked" },
  pending_activation: { label: "READY TO START", tone: "ready" },
  overdue:            { label: "OVERDUE",        tone: "warning" },
  in_session:         { label: "IN SESSION",     tone: "live" },
  completed:          { label: "COMPLETED",      tone: "done" },
  no_show:            { label: "NOT STARTED",    tone: "muted" },
  revoked:            { label: "REVOKED",        tone: "warning" },
  cancelled:          { label: "CANCELLED",      tone: "muted" },
};

const EQUIPMENT_STATUS = {
  pending:   { label: "PENDING",   tone: "booked" },
  approved:  { label: "APPROVED",  tone: "ready" },
  rejected:  { label: "REJECTED",  tone: "warning" },
  fulfilled: { label: "DELIVERED", tone: "done" },
  returned:  { label: "RETURNED",  tone: "muted" },
};

const ENDED = ["completed", "no_show", "revoked", "cancelled"];

function statusNote(b) {
  switch (b.display_status) {
    case "scheduled":          return `Start lecture opens at ${b.start_opens_at}.`;
    case "pending_activation": return `Start lecture is open: press it when your class begins (before ${b.overdue_at}).`;
    case "overdue":            return `Not started: since ${b.overdue_at} an administrator may release this hall. Start it now if your class is on.`;
    case "in_session":         return `Lecture in progress until ${b.end_time}.`;
    case "completed":          return "Lecture held.";
    case "no_show":            return "This lecture was never started.";
    case "revoked":            return "An administrator released this hall because the lecture hadn't started in time.";
    case "cancelled":          return "You cancelled this booking.";
    default:                   return "";
  }
}

// "2026-12-21" -> "Mon 21 Dec 2026"
function formatDate(date) {
  const d = new Date(`${date}T00:00:00`);
  if (Number.isNaN(d.getTime())) return date;
  return d.toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short", year: "numeric" });
}

function Chip({ look }) {
  return <span className={`mb-chip mb-chip--${look.tone}`}>{look.label}</span>;
}

function redirectIfSignedOut(error) {
  if (error?.status === 401) {
    window.location.replace("/public/userin.html");
    return true;
  }
  return false;
}

// Shown when the rep submits the equipment form while the feature is switched off
// (backend/shared/features.php). Nothing is sent.
const EQUIPMENT_NOT_AVAILABLE =
  "Equipment requests are not available yet. This feature will be switched on in a future update, so your request has not been sent.";

// Ask for a projector, microphone, ... for this booking.
function EquipmentForm({ booking, types, enabled, onDone, onCancel }) {
  const [typeId, setTypeId] = useState("");
  const [quantity, setQuantity] = useState(1);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [info, setInfo] = useState("");

  async function handleSubmit(event) {
    event.preventDefault();
    setError("");
    if (!enabled) {
      setInfo(EQUIPMENT_NOT_AVAILABLE);
      return;
    }
    if (!typeId) {
      setError("Choose the equipment you need.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      await apiRequest("request-equipment", {
        method: "POST",
        body: { booking_id: booking.id, type_id: Number(typeId), quantity: Number(quantity), notes: notes.trim() || null },
      });
      onDone("Equipment requested. You'll see here when an administrator approves it.");
    } catch (err) {
      if (redirectIfSignedOut(err)) return;
      setError(err.message);
      setBusy(false);
    }
  }

  return (
    <form className="mb-equipment-form" onSubmit={handleSubmit}>
      <div className="mb-form-row">
        <label className="mb-field">
          <span>Equipment</span>
          <select value={typeId} onChange={(e) => setTypeId(e.target.value)} disabled={busy} autoFocus>
            <option value="">Choose…</option>
            {types.map((t) => (
              <option key={t.id} value={t.id}>
                {t.name.charAt(0).toUpperCase() + t.name.slice(1)} ({t.available} available)
              </option>
            ))}
          </select>
        </label>
        <label className="mb-field mb-field--small">
          <span>Quantity</span>
          <input type="number" min={1} max={10} value={quantity} onChange={(e) => setQuantity(e.target.value)} disabled={busy} />
        </label>
      </div>
      <label className="mb-field">
        <span>Notes <em>(optional)</em></span>
        <input type="text" maxLength={255} placeholder="e.g. Needed at the front of the hall"
          value={notes} onChange={(e) => setNotes(e.target.value)} disabled={busy} />
      </label>
      {info && <p className="mb-message mb-message--info" role="status">{info}</p>}
      {error && <p className="mb-message mb-message--error" role="alert">{error}</p>}
      <div className="mb-actions">
        <button type="button" className="mb-button mb-button--quiet" onClick={onCancel} disabled={busy}>Close</button>
        <button type="submit" className="mb-button mb-button--primary" disabled={busy}>
          {busy ? "Requesting…" : "Request equipment"}
        </button>
      </div>
    </form>
  );
}

function BookingCard({ booking, isToday, equipmentTypes, equipmentEnabled, loadEquipmentTypes, onChanged }) {
  const [mode, setMode] = useState(null); // null | "confirm-cancel" | "equipment"
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const look = STATUS[booking.display_status] ?? { label: booking.status, tone: "muted" };
  const ended = ENDED.includes(booking.display_status);
  const canCancel = isToday && booking.status === "BOOKED" && !ended;
  const canRequest = isToday && ["BOOKED", "ACTIVATED"].includes(booking.status) && !ended;
  const requests = booking.equipment_requests ?? [];

  async function run(action, success) {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      await action();
      setMode(null);
      if (success) setNotice(success);
      onChanged();
    } catch (err) {
      if (redirectIfSignedOut(err)) return;
      setError(err.message);
      onChanged(); // the booking may have changed (e.g. revoked meanwhile)
    } finally {
      setBusy(false);
    }
  }

  const startLecture = () =>
    run(() => apiRequest("start-lecture", { method: "POST", body: { booking_id: booking.id } }), "Lecture started.");
  const cancelBooking = () =>
    run(() => apiRequest("cancel-booking", { method: "POST", body: { booking_id: booking.id } }), "Booking cancelled. The hall is free for others.");
  const withdraw = (requestId) =>
    run(() => apiRequest("withdraw-equipment", { method: "POST", body: { request_id: requestId } }), "Equipment request withdrawn.");

  function openEquipment() {
    setError("");
    setNotice("");
    loadEquipmentTypes();
    setMode("equipment");
  }

  return (
    <li className={`mb-card mb-card--${look.tone}`}>
      <div className="mb-card-top">
        <div className="mb-time" aria-label={`${booking.start_time} to ${booking.end_time}`}>
          <strong>{booking.start_time}</strong>
          <span>{booking.end_time}</span>
        </div>

        <div className="mb-card-main">
          <p className="mb-card-eyebrow">
            {booking.block_name} · {booking.period_label}
            {!isToday && <> · {formatDate(booking.booking_date)}</>}
          </p>
          <h2 className="mb-card-title">{booking.course_code} · {booking.course_title}</h2>
          <p className="mb-card-hall">{booking.hall_name}</p>
          {booking.purpose && <p className="mb-card-purpose">{booking.purpose}</p>}
          {isToday && <p className={`mb-card-note mb-card-note--${look.tone}`}>{statusNote(booking)}</p>}
          {!isToday && ["revoked", "no_show"].includes(booking.display_status) && (
            <p className="mb-card-note">{statusNote(booking)}</p>
          )}
        </div>

        <Chip look={look} />
      </div>

      {requests.length > 0 && (
        <ul className="mb-equipment" aria-label="Equipment requests">
          {requests.map((r) => {
            const eq = EQUIPMENT_STATUS[r.status] ?? { label: r.status.toUpperCase(), tone: "muted" };
            return (
              <li key={r.id}>
                <span className="mb-equipment-name">{r.quantity} × {r.type}</span>
                {r.notes && <span className="mb-equipment-notes">{r.notes}</span>}
                <Chip look={eq} />
                {isToday && r.status === "pending" && (
                  <button type="button" className="mb-text-action" onClick={() => withdraw(r.id)} disabled={busy}
                    aria-label={`Withdraw request for ${r.quantity} ${r.type}`}>
                    WITHDRAW
                  </button>
                )}
              </li>
            );
          })}
        </ul>
      )}

      {notice && <p className="mb-message mb-message--success" role="status">{notice}</p>}
      {error && <p className="mb-message mb-message--error" role="alert">{error}</p>}

      {mode === "confirm-cancel" && (
        <div className="mb-confirm" role="group" aria-label="Confirm cancellation">
          <p>Cancel this booking? {booking.hall_name} becomes free for other reps, and pending equipment requests are withdrawn.</p>
          <div className="mb-actions">
            <button type="button" className="mb-button mb-button--quiet" onClick={() => setMode(null)} disabled={busy}>Keep it</button>
            <button type="button" className="mb-button mb-button--danger" onClick={cancelBooking} disabled={busy}>
              {busy ? "Cancelling…" : "Yes, cancel"}
            </button>
          </div>
        </div>
      )}

      {mode === "equipment" && (
        <EquipmentForm
          booking={booking}
          types={equipmentTypes}
          enabled={equipmentEnabled}
          onCancel={() => setMode(null)}
          onDone={(message) => {
            setMode(null);
            setNotice(message);
            onChanged();
          }}
        />
      )}

      {mode === null && (booking.can_start || canCancel || canRequest) && (
        <div className="mb-actions mb-actions--card">
          {canRequest && (
            <button type="button" className="mb-button mb-button--quiet" onClick={openEquipment} disabled={busy}>
              Request equipment
            </button>
          )}
          {canCancel && (
            <button type="button" className="mb-button mb-button--quiet" onClick={() => setMode("confirm-cancel")} disabled={busy}>
              Cancel booking
            </button>
          )}
          {booking.can_start && (
            <button type="button" className="mb-button mb-button--primary" onClick={startLecture} disabled={busy}>
              {busy ? "Starting…" : "Start lecture"}
            </button>
          )}
        </div>
      )}
    </li>
  );
}

function MyBookings() {
  const navigate = useNavigate();
  const [data, setData] = useState(null);
  const [status, setStatus] = useState("loading"); // loading | ready | error | stale
  const [errorMessage, setErrorMessage] = useState("");
  const [tab, setTab] = useState("today");
  const [equipmentTypes, setEquipmentTypes] = useState([]);

  const load = useCallback(() => {
    apiRequest("my-bookings").then(
      (result) => {
        setData(result);
        setStatus("ready");
      },
      (error) => {
        if (redirectIfSignedOut(error)) return;
        setErrorMessage(error.message);
        setStatus((previous) => (previous === "ready" || previous === "stale" ? "stale" : "error"));
      }
    );
  }, []);

  useEffect(() => {
    load();
    const timer = setInterval(load, REFRESH_MS);
    const onVisible = () => {
      if (document.visibilityState === "visible") load();
    };
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      clearInterval(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [load]);

  const loadEquipmentTypes = useCallback(() => {
    apiRequest("equipment-types").then((result) => setEquipmentTypes(result.equipment_types), () => {});
  }, []);

  const bookings = data?.bookings ?? [];
  const today = data?.today;
  const todays = bookings
    .filter((b) => b.booking_date === today)
    .sort((a, b) => a.start_time.localeCompare(b.start_time));
  const history = bookings.filter((b) => b.booking_date !== today);
  const used = todays.filter((b) => ["BOOKED", "ACTIVATED"].includes(b.status)).length;
  const max = data?.max_bookings_per_day ?? 2;
  const shown = tab === "today" ? todays : history;

  return (
    <main className="mb-page">
      <header className="mb-header">
        <div>
          <h1>My Bookings</h1>
          <p>Today's reservations and your booking history.</p>
        </div>
        <div className="mb-header-side">
          <span className="mb-usage">{status === "loading" ? "–" : `${used}/${max}`} bookings used today</span>
          <button type="button" className="mb-button mb-button--primary" onClick={() => navigate("/browse-halls")}>
            Reserve a hall
          </button>
        </div>
      </header>

      <div className="mb-tabs" role="group" aria-label="Show bookings">
        <button type="button" className={tab === "today" ? "mb-tab mb-tab--active" : "mb-tab"} aria-pressed={tab === "today"}
          onClick={() => setTab("today")}>
          Today ({todays.length})
        </button>
        <button type="button" className={tab === "history" ? "mb-tab mb-tab--active" : "mb-tab"} aria-pressed={tab === "history"}
          onClick={() => setTab("history")}>
          History ({history.length})
        </button>
      </div>

      {(status === "error" || status === "stale") && (
        <div className="mb-message mb-message--error mb-message--banner" role="alert">
          <p>{status === "stale" ? "Couldn't refresh your bookings. " : "Couldn't load your bookings. "}{errorMessage}</p>
          <button type="button" className="mb-text-action" onClick={load}>TRY AGAIN</button>
        </div>
      )}

      {status === "loading" ? (
        <p className="mb-empty" role="status">Loading your bookings…</p>
      ) : status === "error" ? null : shown.length === 0 ? (
        <p className="mb-empty">
          {tab === "today"
            ? "No bookings today. Reserve a free hall from Browse Halls (booking opens at 06:00)."
            : "No past bookings yet."}
        </p>
      ) : (
        <ul className="mb-list" aria-label={tab === "today" ? "Today's bookings" : "Booking history"}>
          {shown.map((booking) => (
            <BookingCard
              key={booking.id}
              booking={booking}
              isToday={booking.booking_date === today}
              equipmentTypes={equipmentTypes}
              equipmentEnabled={data?.equipment_requests_enabled === true}
              loadEquipmentTypes={loadEquipmentTypes}
              onChanged={load}
            />
          ))}
        </ul>
      )}
    </main>
  );
}

export default MyBookings;
