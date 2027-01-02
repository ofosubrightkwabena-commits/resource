import { useEffect, useState } from "react";
import { calculateFreeHalls, getOverview } from "../../services/portalApi";
import { Icon, errorText, formatDateTime, initials } from "./shared";
import { ConfirmDialog } from "./Overlay";
import SchoolImportModal from "./SchoolImportModal";

// Landing page: who is signed in, plus a short summary of each section.
function OverviewPage({ onApiError, onOpenProfile }) {
  const [data, setData] = useState(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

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
      {notice && <p className="ar-dash-banner is-success" role="status">{notice}</p>}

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
        <FreeHallsCard
          status={data?.free_halls}
          loaded={Boolean(data)}
          onApiError={onApiError}
          onCalculated={(result) => {
            setData((previous) => ({ ...previous, free_halls: result.free_halls }));
            setNotice(result.message);
          }}
        />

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

// Free halls are only calculated for a semester once enough reps have uploaded their
// timetables; until then reps can book passed-on lectures only. The button is always
// shown and becomes clickable at reps_needed (or when every rep has uploaded), or at once
// when the school timetable has been imported (optional, "Import school timetable").
function FreeHallsCard({ status, loaded, onApiError, onCalculated }) {
  const [confirming, setConfirming] = useState(false);
  const [importing, setImporting] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const runCalculate = async () => {
    setBusy(true);
    setError("");
    try {
      const result = await calculateFreeHalls();
      setConfirming(false);
      onCalculated(result);
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const head = (
    <div className="ar-overview-card-head">
      <h2>Free Halls</h2>
      {status && !status.calculated_at && (
        <button
          type="button"
          className="ar-btn is-primary is-small"
          disabled={!status.can_calculate}
          onClick={() => { setError(""); setConfirming(true); }}
        >
          <Icon name="calculate" size={16} />
          <span>Calculate free halls</span>
        </button>
      )}
    </div>
  );

  if (!loaded) {
    return <section className="ar-card ar-overview-card">{head}<p className="ar-muted-text">Loading…</p></section>;
  }
  if (!status) {
    return (
      <section className="ar-card ar-overview-card">
        {head}
        <p className="ar-muted-text">
          There is no current semester. Make one current on the <a className="ar-inline-link" href="#semesters">Semesters</a> page.
        </p>
      </section>
    );
  }

  const target = Math.max(1, Math.min(status.reps_needed, status.reps_total));
  const percent = Math.min(100, Math.round((status.reps_uploaded / target) * 100));
  const calculated = Boolean(status.calculated_at);
  const school = status.school;

  return (
    <section className="ar-card ar-overview-card">
      {head}
      {calculated ? (
        <p className="ar-muted-text">
          Calculated for {status.semester_name} on {formatDateTime(status.calculated_at)}. Free halls now
          update automatically each time {school ? "a lecture is passed on or reclaimed" : "a rep uploads or replaces a timetable"}.
        </p>
      ) : school ? (
        <p className="ar-muted-text">
          The school timetable for {status.semester_name} is imported, so you can calculate free halls now.
          Until you do, reps can only book passed-on lectures.
        </p>
      ) : (
        <p className="ar-muted-text">
          Reps are uploading their timetables for {status.semester_name}. Until you calculate free halls,
          reps can only book passed-on lectures. The button works from {status.reps_needed} reps' timetables,
          or once every rep has uploaded; waiting for more makes the free-hall list more accurate.
        </p>
      )}
      <div className="ar-overview-counts ar-overview-counts-3">
        <Count label={school ? "Reps with a class" : "Reps uploaded"} value={status.reps_uploaded} tone="amber" />
        <Count label="Reps in total" value={status.reps_total} />
        <Count label={calculated || school ? "Status" : "Needed"} value={calculated ? "Live" : school ? "Ready" : target} />
      </div>
      {!calculated && !school && (
        <div className="ar-progress" role="progressbar" aria-label="Timetables uploaded"
          aria-valuemin={0} aria-valuemax={target} aria-valuenow={Math.min(status.reps_uploaded, target)}>
          <span style={{ width: `${percent}%` }} />
        </div>
      )}
      {confirming && (
        <ConfirmDialog
          title="Calculate free halls"
          icon="calculate"
          message={school
            ? `Calculate free halls for ${status.semester_name} from the school timetable? Reps will then be able to book every free period. This can't be undone; afterwards free halls update automatically.`
            : `Calculate free halls for ${status.semester_name} from ${status.reps_uploaded} reps' timetables? Reps will then be able to book every free period. This can't be undone; afterwards free halls update automatically as more timetables come in.`}
          confirmLabel="Calculate"
          busy={busy}
          error={error}
          onConfirm={runCalculate}
          onClose={() => setConfirming(false)}
        />
      )}
      <div className="ar-overview-school">
        <p className="ar-muted-text">
          {school
            ? `School timetable: ${school.file_name}, imported ${formatDateTime(school.imported_at)} (${school.classes} class groups, ${school.lectures} lectures). It is the only timetable for this semester.`
            : "Optional: import the school's whole timetable page to cover every class at once. Reps then pick their class group instead of uploading."}
        </p>
        <button type="button" className="ar-btn is-outline is-small" onClick={() => setImporting(true)}>
          <Icon name="upload_file" size={16} />
          <span>{school ? "Import a newer file" : "Import school timetable"}</span>
        </button>
      </div>
      {importing && (
        <SchoolImportModal
          semesterName={status.semester_name}
          onApiError={onApiError}
          onClose={() => setImporting(false)}
          onSaved={(result) => {
            setImporting(false);
            onCalculated(result);
          }}
        />
      )}
    </section>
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
