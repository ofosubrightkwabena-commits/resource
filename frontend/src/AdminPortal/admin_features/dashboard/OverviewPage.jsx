import { useEffect, useState } from "react";
import { getOverview } from "../../services/portalApi";
import { Icon, errorText, formatDateTime, initials } from "./shared";

// Landing page: who is signed in, plus a short summary of each section.
function OverviewPage({ onApiError, onOpenProfile }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");

  useEffect(() => {
    getOverview()
      .then(setData)
      .catch((err) => {
        if (!onApiError(err)) setError(errorText(err));
      });
  }, [onApiError]);

  const profile = data?.profile;
  const reps = data?.reps || { all: 0, active: 0, pending: 0, suspended: 0 };
  const today = data?.bookings_today || { total: 0, in_session: 0, completed: 0, overdue: 0 };
  const name = profile?.full_name || profile?.email || "";

  return (
    <div className="ar-page">
      <section className="ar-card ar-page-head">
        <div className="ar-page-head-text">
          <h1>{name ? `Welcome, ${welcomeName(profile)}` : "Overview"}</h1>
          <p>A quick look at the registry and your administrator account.</p>
        </div>
        <span className="ar-page-head-seal" aria-hidden="true">
          <Icon name="shield" size={160} />
        </span>
      </section>

      {error && <p className="ar-dash-banner is-error" role="alert">{error}</p>}

      <div className="ar-overview-grid">
        <section className="ar-card ar-overview-card">
          <div className="ar-overview-card-head">
            <h2>Your Account</h2>
            <button type="button" className="ar-btn is-outline is-small" onClick={onOpenProfile}>
              <Icon name="edit" size={16} />
              <span>Edit profile</span>
            </button>
          </div>
          <div className="ar-overview-admin">
            <div className="ar-overview-avatar">{initials(profile?.full_name, profile?.email)}</div>
            <div>
              <p className="ar-overview-admin-name">{name || "—"}</p>
              <p className="ar-overview-admin-role">{profile?.role || "System Administrator"}</p>
            </div>
          </div>
          <dl className="ar-overview-facts">
            <Fact label="Email" value={profile?.email} mono />
            <Fact label="Staff ID" value={profile?.staff_id || "Not set"} mono />
            <Fact label="Signed in" value={formatDateTime(data?.signed_in_at)} />
            <Fact label="Account created" value={formatDateTime(profile?.signed_up_at)} />
            <Fact label="Active administrators" value={data ? String(data.active_admins) : "—"} mono />
          </dl>
        </section>

        <div className="ar-overview-stack">
        <section className="ar-card ar-overview-card">
          <div className="ar-overview-card-head">
            <h2>Timetable &amp; Reservations</h2>
            <a className="ar-btn is-outline is-small" href="#timetable">
              <span>Open</span>
              <Icon name="arrow_forward" size={16} />
            </a>
          </div>
          <p className="ar-muted-text">
            Today's hall bookings by hall. Bookings not activated in time can be revoked to
            release the hall. Past days are in <a className="ar-inline-link" href="#history">Booking History</a>.
          </p>
          <div className="ar-overview-counts">
            <Count label="Booked today" value={today.total} />
            <Count label="In session" value={today.in_session} tone="amber" />
            <Count label="Completed" value={today.completed} />
            <Count label="Overdue" value={today.overdue} tone="danger" />
          </div>
        </section>

        <section className="ar-card ar-overview-card">
          <div className="ar-overview-card-head">
            <h2>User Management</h2>
            <a className="ar-btn is-outline is-small" href="#users">
              <span>Open</span>
              <Icon name="arrow_forward" size={16} />
            </a>
          </div>
          <p className="ar-muted-text">
            Add course representatives, set their first password, and suspend or
            remove access.
          </p>
          <div className="ar-overview-counts">
            <Count label="Total" value={reps.all} />
            <Count label="Active" value={reps.active} tone="amber" />
            <Count label="Awaiting sign-in" value={reps.pending} />
            <Count label="Suspended" value={reps.suspended} tone="danger" />
          </div>
          <h3 className="ar-overview-subhead">Recently added</h3>
          {data && data.recent_reps.length === 0 && (
            <p className="ar-muted-text">No representatives added yet.</p>
          )}
          <ul className="ar-overview-recent">
            {(data?.recent_reps || []).map((rep) => (
              <li key={rep.student_id}>
                <span className="ar-overview-recent-name">{rep.full_name}</span>
                <span className="ar-mono">{rep.student_id}</span>
                <span className={`ar-status is-${rep.status}`}>
                  <span className="ar-status-dot" />
                  {rep.status === "pending" ? "Pending" : rep.status}
                </span>
              </li>
            ))}
          </ul>
        </section>
        </div>
      </div>
    </div>
  );
}

function welcomeName(profile) {
  if (!profile?.full_name) return "Administrator";
  return profile.full_name;
}

function Fact({ label, value, mono }) {
  return (
    <div className="ar-overview-fact">
      <dt>{label}</dt>
      <dd className={mono ? "ar-mono" : ""}>{value || "—"}</dd>
    </div>
  );
}

function Count({ label, value, tone = "navy" }) {
  return (
    <div className={`ar-overview-count is-${tone}`}>
      <span className="ar-overview-count-value">{value}</span>
      <span className="ar-overview-count-label">{label}</span>
    </div>
  );
}

export default OverviewPage;
