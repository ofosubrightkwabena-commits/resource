import { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import { apiRequest } from "../services/api";
import "../styles/dashboard.css";

const REFRESH_MS = 60_000; // keep "doors open in" and free halls current

function Dashboard() {
  const navigate = useNavigate();
  const [dashboardData, setDashboardData] = useState(null);
  const [status, setStatus] = useState("loading"); // loading | ready | error | stale
  const [errorMessage, setErrorMessage] = useState("");

  const loadDashboard = useCallback(() => {
    apiRequest("dashboard").then(
      (data) => {
        setDashboardData(data.dashboard);
        setStatus("ready");
      },
      (error) => {
        if (error.status === 401) {
          window.location.replace("/public/userin.html");
          return;
        }
        setErrorMessage(error.message);
        // Keep showing the last data if we had some.
        setStatus((previous) => (previous === "ready" || previous === "stale" ? "stale" : "error"));
      }
    );
  }, []);

  useEffect(() => {
    loadDashboard();
    const timer = setInterval(loadDashboard, REFRESH_MS);
    const onVisible = () => {
      if (document.visibilityState === "visible") loadDashboard();
    };
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      clearInterval(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [loadDashboard]);

  const loading = status === "loading";

  const statistics = dashboardData?.statistics ?? {};
  const upcomingToday = statistics.upcoming_today ?? 0;
  const vacantSpaces = statistics.vacant_spaces ?? 0;
  const currentBooking = dashboardData?.current_booking ?? null;
  const upcomingSchedule = Array.isArray(dashboardData?.upcoming_schedule)
    ? dashboardData.upcoming_schedule
    : [];

  const goToBrowseHalls = () => navigate("/browse-halls");
  const goToBookings = () => navigate("/bookings");

  const formatTime = (value) => {
    if (!value) return "--:--";
    // Accepts a time string such as "13:30" or an ISO date string.
    const date = new Date(value);
    if (!Number.isNaN(date.getTime()) && String(value).includes("T")) {
      return new Intl.DateTimeFormat(undefined, {
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
      }).format(date);
    }
    return String(value).slice(0, 5);
  };

  // 72 -> "1 hr 12 min", 5 -> "5 min"
  const formatMinutes = (minutes) => formatDuration(Math.max(0, minutes ?? 0));

  function formatDuration(minutes) {
    if (minutes == null) return "";
    const hours = Math.floor(minutes / 60);
    const remainder = minutes % 60;
    if (hours && remainder) return `${hours} hr ${remainder} min`;
    if (hours) return `${hours} hr`;
    return `${remainder} min`;
  }

  return (
    <main className="ar-dashboard">
      <section className="ar-welcome">
        <div className="ar-welcome-copy">
          <div className="ar-role-label">
            <span className="ar-role-dot" />
            COURSE REP <span className="ar-role-separator">•</span> RESOURCE MANAGEMENT
          </div>
          <h1>Welcome to WIUC-Resource Finder</h1>
          <p>
            Find available lecture halls, reserve and manage spaces for your
            lectures. You can also explore campus equipment availability,
            including projectors, microphones, and speakers, to support your
            teaching and learning activities.
          </p>
        </div>
        <button className="ar-button ar-button-primary ar-reserve-button" onClick={goToBrowseHalls}>
          <span className="ar-button-plus" aria-hidden="true">＋</span>
          Reserve Hall
        </button>
      </section>

      {(status === "error" || status === "stale") && (
        <div className="ar-alert" role="alert">
          <p>
            {status === "stale" ? "Couldn't refresh the dashboard. " : "Couldn't load your dashboard. "}
            {errorMessage}
          </p>
          <button type="button" className="ar-text-action" onClick={loadDashboard}>
            TRY AGAIN <span aria-hidden="true">↻</span>
          </button>
        </div>
      )}

      <section className="ar-overview-grid" aria-label="Dashboard overview">
        <div className="ar-stat-group">
          <article className="ar-card ar-stat-card">
            <div className="ar-stat-topline">
              <span className="ar-eyebrow">SCHEDULED SESSIONS</span>
              <span className="ar-icon-tile ar-icon-blue" aria-hidden="true">
                <CalendarIcon />
              </span>
            </div>
            <div className="ar-stat-value-row">
              <strong className="ar-stat-value">{loading ? "–" : upcomingToday}</strong>
              <span className="ar-stat-description">Upcoming Today</span>
            </div>
            <p className="ar-stat-footnote">
              {loading ? "Loading…" : upcomingToday > 0 ? "Your booked sessions still to come today" : "No sessions booked for the rest of today"}
            </p>
          </article>

          <article className="ar-card ar-stat-card">
            <div className="ar-stat-topline">
              <span className="ar-eyebrow">FREE CHAMBERS NOW</span>
              <span className="ar-icon-tile ar-icon-neutral" aria-hidden="true">
                <HallIcon />
              </span>
            </div>
            <div className="ar-stat-value-row">
              <strong className="ar-stat-value">{loading ? "–" : vacantSpaces}</strong>
              <span className="ar-stat-description">Vacant Spaces</span>
            </div>
            {<p className="ar-stat-footnote ar-stat-link" onClick={goToBrowseHalls} role="button" tabIndex={0}
              onKeyDown={(event) => event.key === "Enter" && goToBrowseHalls()}>
              Browse available halls <span aria-hidden="true">→</span>
            </p>}
          </article>
        </div>

        <aside className="ar-policy-card">
          <div className="ar-policy-heading">
            <span className="ar-policy-shield" aria-hidden="true"><ShieldIcon /></span>
            <h2>Booking Registry Protocol</h2>
            <span className="ar-policy-tag">POLICY DOC</span>
          </div>
          <p>
            Course Representatives must secure hall sign-off at least 45
            minutes prior to scheduled lecture starts. Any unconfirmed
            chambers revert to open study space. Each course rep is privy to
            a maximum of 2 reservations per day. Lecture halls cannot be
            prebooked for upcoming days, hence reps should be reserve halls in hast.
          </p>
        </aside>
      </section>

      {currentBooking && (
        <section className="ar-current-booking" aria-label="Current booking">
          <div className="ar-current-topline">
            <div className="ar-current-status">
              <span className="ar-imminent-badge">
                {currentBooking.minutes_until_start != null ? "NEXT SESSION" : "CURRENT SESSION"}
              </span>
              <span className="ar-door-time">
                <span className="ar-status-dot" />
                {currentBooking.minutes_until_start != null
                  ? `Doors open in ${formatMinutes(currentBooking.minutes_until_start)}`
                  : `In session · ${formatMinutes(currentBooking.minutes_remaining)} left`}
              </span>
            </div>
            {currentBooking.hall_code && (
              <span className="ar-room-code">CODE: {currentBooking.hall_code}</span>
            )}
          </div>
          <div className="ar-current-course">
            {currentBooking.course_code && (
              <p className="ar-current-eyebrow">
                COURSE MODULE {currentBooking.course_code}
              </p>
            )}
            <h2>{currentBooking.course_title || "Current booking"}</h2>
            <div className="ar-current-meta">
              <span><ClockIcon /> {formatTime(currentBooking.start_time)} – {formatTime(currentBooking.end_time)}
                {currentBooking.duration_minutes != null && ` (${formatDuration(currentBooking.duration_minutes)})`}
              </span>
              {currentBooking.lecturer_name && <span><UserIcon /> {currentBooking.lecturer_name}</span>}
            </div>
          </div>
          <div className="ar-current-progress">
            <div className="ar-progress-heading">
              <span><UserCheckIcon /> Booking status</span>
              <strong>{currentBooking.status || "CONFIRMED"}</strong>
            </div>
            <div className="ar-progress-track"><span /></div>
            {currentBooking.hall_name && <p className="ar-progress-caption">{currentBooking.hall_name}</p>}
            {currentBooking.status === "PENDING" && currentBooking.confirm_by && (
              <p className="ar-progress-caption ar-confirm-warning">
                Not confirmed yet: confirm by {currentBooking.confirm_by} or the hall will be released.
              </p>
            )}
          </div>
        </section>
      )}

      <section className="ar-quick-section">
        <div className="ar-section-heading">
          <h2>Registry Quick Actions</h2>
          <span className="ar-eyebrow">REP CREDENTIALS ACTIVE</span>
        </div>
        <div className="ar-quick-grid">
          <button className="ar-card ar-quick-card" onClick={goToBrowseHalls}>
            <span className="ar-icon-tile ar-icon-blue"><AddSquareIcon /></span>
            <span className="ar-quick-title">Quick Reserve</span>
            <span className="ar-quick-description">Lock an available lecture hall</span>
          </button>
          <button className="ar-card ar-quick-card" onClick={goToBookings}>
            <span className="ar-icon-tile ar-icon-neutral"><EquipmentIcon /></span>
            <span className="ar-quick-title">Equipment Requisition</span>
            <span className="ar-quick-description">Mics, stands &amp; teleprompter</span>
          </button>
        </div>
      </section>

      <section className="ar-schedule-card">
        <div className="ar-schedule-header">
          <div>
            <h2>Upcoming Schedule Timeline</h2>
            <p>Confirmed reservations for today</p>
          </div>
          <button className="ar-text-action" onClick={goToBookings}>
            VIEW BOOKINGS <span aria-hidden="true">→</span>
          </button>
        </div>

        {upcomingSchedule.length === 0 ? (
          <div className="ar-empty-schedule">
            <span className="ar-empty-icon"><CalendarIcon /></span>
            <p>No upcoming schedule</p>
          </div>
        ) : (
          <div className="ar-schedule-list">
            {upcomingSchedule.map((item, index) => (
              <article className="ar-schedule-item" key={item.id ?? `${item.start_time}-${item.hall_code}-${index}`}>
                <div className="ar-time-block">
                  <strong>{formatTime(item.start_time)}</strong>
                  <span>TODAY</span>
                </div>
                <div className="ar-schedule-details">
                  <div className="ar-schedule-title-row">
                    {item.hall_code && <span className="ar-hall-chip">{item.hall_code}</span>}
                    <h3>{item.course_title || item.course_code || "Scheduled session"}</h3>
                  </div>
                  <p>
                    {item.duration_minutes != null && `${formatDuration(item.duration_minutes)}`}
                    {item.capacity != null && ` • ${item.capacity} capacity`}
                    {item.lecturer_name && ` • ${item.lecturer_name}`}
                  </p>
                </div>
                <span className="ar-confirmed-badge">{item.status || "CONFIRMED"}</span>
              </article>
            ))}
          </div>
        )}
      </section>
    </main>
  );
}

function CalendarIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 9h16"/></svg>;
}
function HallIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 20V5h10v15M15 9h4v11M3 20h18M9 9h2M9 13h2M9 17h2"/></svg>;
}
function ShieldIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 19 6v5c0 4.5-2.9 8-7 10-4.1-2-7-5.5-7-10V6l7-3Z"/></svg>;
}
function ClockIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/></svg>;
}
function UserIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3"/><path d="M5 20c.5-4 3-6 7-6s6.5 2 7 6"/></svg>;
}
function UserCheckIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3 20c.4-4 2.4-6 6-6 1.3 0 2.4.3 3.2.8M15 17l2 2 4-5"/></svg>;
}
function AddSquareIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="2"/><path d="M12 8v8M8 12h8"/></svg>;
}
function EquipmentIcon() {
  return <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h12v8H4zM7 4h12v8M8 15v3h8v-3M10 18v2M14 18v2M16 10h4v7h-4"/></svg>;
}

export default Dashboard;
