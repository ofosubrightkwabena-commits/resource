import { useCallback, useEffect, useMemo, useState } from "react";
import { getTimetableToday, revokeBooking } from "../../services/portalApi";
import { Icon, errorText, optionLabel } from "./shared";
import { ConfirmDialog } from "./Overlay";

const REFRESH_MS = 60 * 1000;

// How each booking state looks on its card (DESIGN.md colours).
const CARD = {
  overdue: { tone: "flagged", badge: "Overdue", icon: null },
  no_show: { tone: "flagged", badge: "No-show", icon: "event_busy" },
  in_session: { tone: "session", badge: "In session", icon: "wifi_tethering" },
  completed: { tone: "done", badge: "Completed", icon: "check_circle" },
  pending_activation: { tone: "pending", badge: "Activation open", icon: "hourglass_top" },
  scheduled: { tone: "scheduled", badge: "Scheduled", icon: "schedule" },
};

// Timetable & Reservation Governance: today's bookings by hall. Overdue
// bookings (not activated in their window) can be revoked to free the hall.
function TimetablePage({ options, onApiError }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  const [filter, setFilter] = useState("");
  const [notice, setNotice] = useState("");
  const [target, setTarget] = useState(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  const load = useCallback(async () => {
    try {
      setData(await getTimetableToday());
      setError("");
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
    }
  }, [onApiError]);

  // Statuses depend on the clock, so refresh every minute.
  useEffect(() => {
    load();
    const timer = setInterval(load, REFRESH_MS);
    return () => clearInterval(timer);
  }, [load]);

  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(""), 6000);
    return () => clearTimeout(timer);
  }, [notice]);

  const halls = useMemo(() => {
    const query = filter.trim().toLowerCase();
    if (!data) return [];
    if (!query) return data.halls;
    return data.halls
      .map((hall) => {
        const hallMatch = `${hall.name} ${hall.block}`.toLowerCase().includes(query);
        const bookings = hallMatch
          ? hall.bookings
          : hall.bookings.filter((b) =>
              `${b.course_code} ${b.course_title} ${b.rep.name}`.toLowerCase().includes(query)
            );
        return { ...hall, bookings };
      })
      .filter((hall) => hall.bookings.length > 0);
  }, [data, filter]);

  async function confirmRevoke() {
    setBusy(true);
    setActionError("");
    try {
      const result = await revokeBooking(target.id);
      setTarget(null);
      setNotice(result.message);
      load();
    } catch (err) {
      if (!onApiError(err)) setActionError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  const stats = data?.stats;

  return (
    <div className="ar-page">
      <h1 className="ar-page-title">Timetable &amp; Reservation Governance</h1>

      {stats && stats.overdue > 0 && (
        <section className="ar-alert" role="alert">
          <div className="ar-alert-icon"><Icon name="gavel" size={22} /></div>
          <div>
            <p className="ar-alert-title">
              Administrative Action Required: {stats.overdue}{" "}
              {stats.overdue === 1 ? "Booking" : "Bookings"} Overdue for Activation
            </p>
            <p className="ar-alert-text">
              Course representatives did not activate within the grace window. These halls
              are held but empty. Revoke the booking to release the hall.
            </p>
          </div>
        </section>
      )}

      <section className="ar-stats is-three">
        <TileStat label="Total Inventory Today" icon="meeting_room" value={stats?.total}
          note="Scheduled Slots" />
        <TileStat label="Active Lectures" icon="account_circle" value={stats?.in_session}
          chip="Verified Present" />
        <TileStat label="Available Halls" icon="event_available" value={stats?.halls_free_now}
          note={stats ? `of ${stats.active_halls} halls free now` : "Halls free now"} tone="amber" />
      </section>

      <section className="ar-toolbar">
        <div className="ar-toolbar-tab">
          <Icon name="pending_actions" size={17} />
          <span>Active Reservations &amp; Revocation Queue</span>
        </div>
        <div className="ar-toolbar-filter">
          <Icon name="filter_alt" size={16} className="ar-toolbar-filter-icon" />
          <input type="search" value={filter} onChange={(e) => setFilter(e.target.value)}
            placeholder="Filter by hall, code, or rep..." aria-label="Filter bookings" />
        </div>
      </section>

      {notice && <p className="ar-dash-banner is-success" role="status">{notice}</p>}
      {error && <p className="ar-dash-banner is-error" role="alert">{error}</p>}

      <section className="ar-card ar-legend-card">
        <span className="ar-legend-title">Institutional Halls</span>
        <div className="ar-legend">
          <span className="ar-legend-item"><span className="ar-legend-dot is-navy" />Active Verified Lecture</span>
          <span className="ar-legend-item"><span className="ar-legend-dot is-red" />Unactivated / Flagged</span>
        </div>
        {data && <span className="ar-legend-updated">Updated {data.now} · refreshes every minute</span>}
      </section>

      <section className="ar-card ar-grid-card">
        <table className="ar-hall-grid">
          <thead>
            <tr>
              <th className="ar-hall-col">Hall</th>
              <th>Scheduled Reservations</th>
            </tr>
          </thead>
          <tbody>
            {halls.map((hall) => (
              <tr key={hall.id}>
                <td className="ar-hall-col">
                  <span className="ar-hall-name">{hall.name}</span>
                  <span className="ar-hall-meta">{hall.block}</span>
                </td>
                <td className="ar-hall-slots">
                  <div className="ar-slot-grid">
                    {hall.bookings.map((booking) => (
                      <SlotCard key={booking.id} booking={booking} options={options}
                        onRevoke={() => { setActionError(""); setTarget({ ...booking, hallName: hall.name }); }} />
                    ))}
                  </div>
                </td>
              </tr>
            ))}
            {data && halls.length === 0 && (
              <tr>
                <td colSpan={2} className="ar-table-empty">
                  {filter ? "No bookings match this filter." : "No active bookings for today."}
                </td>
              </tr>
            )}
            {!data && !error && (
              <tr><td colSpan={2} className="ar-table-empty">Loading today's timetable...</td></tr>
            )}
          </tbody>
        </table>
      </section>

      {target && (
        <ConfirmDialog
          title="Revoke Booking"
          icon="gavel"
          danger
          message={`Revoke ${target.course_code} in ${target.hallName} (${target.start}–${target.end}, booked by ${target.rep.name})? The rep did not activate it, and the hall will be released immediately.`}
          confirmLabel="Confirm & Release Hall"
          busy={busy}
          error={actionError}
          onClose={() => setTarget(null)}
          onConfirm={confirmRevoke}
        />
      )}
    </div>
  );
}

function TileStat({ label, icon, value, note, chip, tone = "navy" }) {
  return (
    <div className={`ar-card ar-tile is-${tone}`}>
      <div className="ar-tile-top">
        <span className="ar-tile-label">{label}</span>
        <Icon name={icon} size={20} className="ar-tile-icon" />
      </div>
      <div className="ar-tile-value-row">
        <span className="ar-tile-value">{value ?? "—"}</span>
        {note && <span className="ar-tile-note">{note}</span>}
        {chip && <span className="ar-tile-chip">{chip}</span>}
      </div>
    </div>
  );
}

function SlotCard({ booking, options, onRevoke }) {
  const look = CARD[booking.display_status] || CARD.scheduled;
  const cohort = options ? optionLabel(options.cohorts, booking.rep.cohort_code, "short") : "";
  const dept = options ? optionLabel(options.departments, booking.rep.department_code, "short") : "";
  const flagged = look.tone === "flagged";

  return (
    <div className={`ar-slot is-${look.tone}`}>
      <div>
        <div className="ar-slot-top">
          <span className="ar-slot-time">{booking.start}–{booking.end}</span>
          <span className="ar-slot-badge">{look.badge}</span>
        </div>
        <div className="ar-slot-title" title={`${booking.course_code} · ${booking.course_title}`}>
          {booking.course_code} · {booking.course_title}
        </div>
        <div className="ar-slot-rep">Rep: {booking.rep.name}</div>
      </div>
      <div className="ar-slot-bottom">
        {booking.display_status === "overdue" ? (
          <>
            <span className="ar-slot-foot">Not activated</span>
            <button type="button" className="ar-slot-revoke" onClick={onRevoke}>Revoke Now</button>
          </>
        ) : (
          <>
            <span className="ar-slot-foot">
              {booking.display_status === "pending_activation"
                ? `Start by ${booking.activation_window[1]}`
                : booking.display_status === "in_session" && booking.activated_at
                  ? `Activated ${booking.activated_at.slice(11)}`
                  : flagged
                    ? "Never activated"
                    : `${cohort} ${dept}`.trim()}
            </span>
            {look.icon && <Icon name={look.icon} size={16} />}
          </>
        )}
      </div>
    </div>
  );
}

export default TimetablePage;
