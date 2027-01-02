import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { apiRequest } from "../services/api";
import "../styles/notifications.css";

const REFRESH_MS = 60_000;

// How each notification type is shown. "approval" types appear under Approvals
// (a lecture the rep started: the booking is in use).
const TYPE_INFO = {
  booking_created:   { heading: "Reservation Booked",    eyebrow: "BOOKED SLOT" },
  booking_started:   { heading: "Lecture Started",       eyebrow: "IN SESSION", approval: true },
  booking_revoked:   { heading: "Reservation Revoked",   eyebrow: "REVOKED SLOT", tone: "warning" },
  booking_cancelled: { heading: "Reservation Cancelled", eyebrow: "CANCELLED SLOT", tone: "muted" },
  password_changed:  { heading: "Password Changed",      eyebrow: "ACCOUNT" },
  password_reset:    { heading: "Password Reset by Admin", eyebrow: "ACCOUNT", tone: "warning" },
  account_reinstated: { heading: "Access Restored",      eyebrow: "ACCOUNT" },
  release_dropped:   { heading: "Passed-on Lecture Removed", eyebrow: "PASS IT ON", tone: "warning" },
};

const TABS = [
  { id: "all", label: "All" },
  { id: "unread", label: "Unread" },
  { id: "approvals", label: "Approvals" },
];

function typeInfo(notification) {
  return TYPE_INFO[notification.type] ?? { heading: notification.title, eyebrow: "UPDATE" };
}

// "Reservation Confirmed: Data Structures and Algorithms"
function displayTitle(notification) {
  const { heading } = typeInfo(notification);
  const subject = notification.booking?.course_title || notification.booking?.hall_name;
  return subject ? `${heading}: ${subject}` : heading;
}

function matchesTab(notification, tab) {
  if (tab === "unread") return !notification.is_read;
  if (tab === "approvals") return Boolean(typeInfo(notification).approval);
  return true;
}

function matchesSearch(notification, query) {
  if (!query) return true;
  const b = notification.booking ?? {};
  return [displayTitle(notification), notification.message, b.course_code, b.course_title, b.hall_name, b.block_name, b.day_name]
    .filter(Boolean)
    .some((value) => value.toLowerCase().includes(query));
}

// "Today, 09:14" / "Yesterday, 17:02" / "Mon 14 Dec, 08:30"
function formatWhen(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return "";
  const time = date.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit", hour12: false });
  const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  const days = Math.round((startOfDay(new Date()) - startOfDay(date)) / 86_400_000);
  if (days === 0) return `Today, ${time}`;
  if (days === 1) return `Yesterday, ${time}`;
  return `${date.toLocaleDateString([], { weekday: "short", day: "numeric", month: "short" })}, ${time}`;
}

function SearchIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <circle cx="10.5" cy="10.5" r="6.5" />
      <path d="m15.5 15.5 5 5" />
    </svg>
  );
}

function NotificationCard({ notification, onMarkRead }) {
  const info = typeInfo(notification);
  const booking = notification.booking;
  const unread = !notification.is_read;
  const title = displayTitle(notification);
  const eyebrowClass = info.tone ? `nt-slot-eyebrow nt-slot-eyebrow--${info.tone}` : "nt-slot-eyebrow";

  return (
    <li className={unread ? "nt-card nt-card--unread" : "nt-card"}>
      <div className="nt-card-main">
        <h2 className="nt-card-title">
          {unread && <span className="nt-unread-dot" aria-hidden="true" />}
          {title}
          {unread && <span className="nt-visually-hidden"> (unread)</span>}
        </h2>
        {notification.message && <p className="nt-card-message">{notification.message}</p>}
        <div className="nt-card-meta">
          <time dateTime={notification.created_at}>{formatWhen(notification.created_at)}</time>
          {unread && (
            <button
              type="button"
              className="nt-text-action"
              aria-label={`Mark “${title}” as read`}
              onClick={() => onMarkRead([notification.id])}
            >
              MARK AS READ
            </button>
          )}
        </div>
      </div>

      <div className="nt-card-slot">
        <p className={eyebrowClass}>
          {info.eyebrow}
        </p>
        {booking && (
          <>
            <p className="nt-slot-time">
              {booking.day_name} • {booking.start_time} – {booking.end_time}
            </p>
            <p className="nt-slot-hall">
              {booking.hall_name} ({booking.block_name})
            </p>
          </>
        )}
      </div>
    </li>
  );
}

function Notifications() {
  const [items, setItems] = useState([]);
  const [status, setStatus] = useState("loading"); // loading | ready | error | stale
  const [errorMessage, setErrorMessage] = useState("");
  const [actionError, setActionError] = useState("");
  const [tab, setTab] = useState("all");
  const [query, setQuery] = useState("");
  // Ids marked read on this page. A refresh that was already under way when the rep
  // clicked could still say "unread"; these ids stay read regardless.
  const readLocally = useRef(new Set());

  const load = useCallback(() => {
    apiRequest("notifications").then(
      (data) => {
        setItems(
          data.notifications.map((n) => (readLocally.current.has(n.id) ? { ...n, is_read: true } : n))
        );
        setStatus("ready");
        setActionError("");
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

  const counts = useMemo(
    () => Object.fromEntries(TABS.map(({ id }) => [id, items.filter((n) => matchesTab(n, id)).length])),
    [items]
  );

  const normalisedQuery = query.trim().toLowerCase();
  const visible = items.filter((n) => matchesTab(n, tab) && matchesSearch(n, normalisedQuery));

  // ids = null means every unread notification on screen. Sends explicit ids so a
  // notification that arrived after the last refresh isn't marked read unseen.
  // Updates the list first and undoes it if the request fails.
  async function markRead(ids) {
    const targets = ids ?? items.filter((n) => !n.is_read).map((n) => n.id);
    if (targets.length === 0) return;
    const setRead = (value) =>
      setItems((previous) => previous.map((n) => (targets.includes(n.id) ? { ...n, is_read: value } : n)));

    targets.forEach((id) => readLocally.current.add(id));
    setRead(true);
    setActionError("");
    try {
      await apiRequest("mark-notifications-read", { method: "POST", body: { ids: targets } });
    } catch (error) {
      if (error.status === 401) {
        window.location.replace("/public/userin.html");
        return;
      }
      targets.forEach((id) => readLocally.current.delete(id));
      setRead(false);
      setActionError(error.message);
    }
  }

  function emptyMessage() {
    if (normalisedQuery) return `No notifications match “${query.trim()}”.`;
    if (tab === "unread") return "You're all caught up. No unread notifications.";
    if (tab === "approvals") return "No started lectures yet.";
    return "No notifications yet. Updates about your reservations will appear here.";
  }

  return (
    <main className="nt-page">
      <header className="nt-header">
        <h1>Notifications</h1>
        <p>Reservation alerts for your cohort.</p>
      </header>

      <div className="nt-toolbar">
        <div className="nt-tabs" role="group" aria-label="Filter notifications">
          {TABS.map(({ id, label }) => (
            <button
              key={id}
              type="button"
              className={tab === id ? "nt-tab nt-tab--active" : "nt-tab"}
              aria-pressed={tab === id}
              onClick={() => setTab(id)}
            >
              {label} ({counts[id]})
            </button>
          ))}
        </div>

        <div className="nt-toolbar-end">
          {counts.unread > 0 && (
            <button type="button" className="nt-text-action" onClick={() => markRead(null)}>
              MARK ALL AS READ
            </button>
          )}
          <label className="nt-search">
            <SearchIcon />
            <input
              type="search"
              placeholder="Search notifications, modules, halls..."
              aria-label="Search notifications"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
            />
          </label>
        </div>
      </div>

      {(status === "error" || status === "stale") && (
        <div className="nt-alert" role="alert">
          <p>
            {status === "stale" ? "Couldn't refresh notifications. " : "Couldn't load notifications. "}
            {errorMessage}
          </p>
          <button type="button" className="nt-text-action" onClick={load}>TRY AGAIN</button>
        </div>
      )}
      {actionError && (
        <div className="nt-alert" role="alert">
          <p>Couldn't mark as read. {actionError}</p>
        </div>
      )}

      {status === "loading" ? (
        <p className="nt-empty" role="status">Loading notifications…</p>
      ) : status === "error" ? null : visible.length === 0 ? (
        <p className="nt-empty">{emptyMessage()}</p>
      ) : (
        <ul className="nt-list" aria-label="Notifications">
          {visible.map((notification) => (
            <NotificationCard key={notification.id} notification={notification} onMarkRead={markRead} />
          ))}
        </ul>
      )}
    </main>
  );
}

export default Notifications;
