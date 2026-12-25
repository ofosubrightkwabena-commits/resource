import { useCallback, useEffect, useState } from "react";
import {
  listReps,
  suspendRep,
  reinstateRep,
  deleteRep,
} from "../../services/portalApi";
import { Icon, initials, errorText, optionLabel } from "./shared";
import { Modal, ConfirmDialog } from "./Overlay";
import RepFormModal from "./RepFormModal";
import Pagination from "./Pagination";

const PAGE_SIZE = 10;

const TABS = [
  { id: "all", label: "All Users" },
  { id: "active", label: "Active" },
  { id: "suspended", label: "Suspended" },
  { id: "pending", label: "Pending Verification" },
];

const STATUS_LABELS = {
  active: "Active",
  suspended: "Suspended",
  pending: "Awaiting first sign-in",
};

// User & Representative Directory: list, search, filter, add, edit,
// suspend / reinstate and delete course reps.
function UserManagementPage({ options, onApiError }) {
  const [search, setSearch] = useState("");
  const [query, setQuery] = useState("");
  const [tab, setTab] = useState("all");
  const [page, setPage] = useState(1);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [notice, setNotice] = useState("");

  const [formRep, setFormRep] = useState(undefined); // undefined = closed, null = add, rep = edit
  const [suspendTarget, setSuspendTarget] = useState(null);
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [actionBusy, setActionBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  // Wait until typing pauses before searching.
  useEffect(() => {
    const timer = setTimeout(() => {
      setQuery(search.trim());
      setPage(1);
    }, 300);
    return () => clearTimeout(timer);
  }, [search]);

  const load = useCallback(async () => {
    setLoading(true);
    setLoadError("");
    try {
      const result = await listReps({ search: query, status: tab, page, pageSize: PAGE_SIZE });
      setData(result);
      if (result.page !== page) setPage(result.page);
    } catch (error) {
      if (!onApiError(error)) setLoadError(errorText(error));
    } finally {
      setLoading(false);
    }
  }, [query, tab, page, onApiError]);

  useEffect(() => {
    load();
  }, [load]);

  // Success messages fade after a few seconds.
  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(""), 5000);
    return () => clearTimeout(timer);
  }, [notice]);

  function done(message) {
    setNotice(message);
    setFormRep(undefined);
    setSuspendTarget(null);
    setDeleteTarget(null);
    setActionError("");
    load();
  }

  async function runAction(action) {
    setActionBusy(true);
    setActionError("");
    try {
      const result = await action();
      done(result.message);
    } catch (error) {
      if (!onApiError(error)) setActionError(errorText(error));
    } finally {
      setActionBusy(false);
    }
  }

  async function handleReinstate(rep) {
    setNotice("");
    try {
      const result = await reinstateRep(rep.id);
      done(result.message);
    } catch (error) {
      if (!onApiError(error)) setLoadError(errorText(error));
    }
  }

  const counts = data?.counts || { all: 0, active: 0, suspended: 0, pending: 0 };
  const reps = data?.reps || [];
  const first = data && data.total ? (data.page - 1) * PAGE_SIZE + 1 : 0;
  const last = data ? Math.min(data.page * PAGE_SIZE, data.total) : 0;

  return (
    <div className="ar-page">
      <section className="ar-card ar-page-head">
        <div className="ar-page-head-text">
          <h1>User &amp; Representative Directory</h1>
          <p>Authorize course representatives, regulate booking privileges.</p>
        </div>
        <button
          type="button"
          className="ar-btn is-primary is-large"
          onClick={() => setFormRep(null)}
          disabled={!options}
        >
          <Icon name="person_add" size={19} />
          <span>Add Representative</span>
        </button>
        <span className="ar-page-head-seal" aria-hidden="true">
          <Icon name="shield" size={160} />
        </span>
      </section>

      <section className="ar-stats">
        <Stat label="Total Registered Reps" value={counts.all} icon="groups" />
        <Stat label="Active Course Reps" value={counts.active} icon="verified_user"
          tone="amber" note="Cleared for real-time bookings" />
        <Stat label="Suspended Accounts" value={counts.suspended} icon="gavel"
          tone="danger" note="No-show & policy breaches" />
      </section>

      <section className="ar-card ar-filters">
        <div className="ar-search">
          <Icon name="search" size={18} className="ar-search-icon" />
          <input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Filter by rep name, student ID, department, or cohort..."
            aria-label="Search representatives"
          />
        </div>
        <div className="ar-tabs" role="tablist" aria-label="Filter by status">
          {TABS.map((t) => (
            <button
              key={t.id}
              type="button"
              role="tab"
              aria-selected={tab === t.id}
              className={`ar-tab is-tab-${t.id}` + (tab === t.id ? " is-selected" : "")}
              onClick={() => {
                setTab(t.id);
                setPage(1);
              }}
            >
              {t.label} ({counts[t.id] ?? 0})
            </button>
          ))}
        </div>
      </section>

      {notice && <p className="ar-dash-banner is-success" role="status">{notice}</p>}
      {loadError && <p className="ar-dash-banner is-error" role="alert">{loadError}</p>}

      <section className="ar-card ar-table-card">
        <div className="ar-table-scroll">
          <table className="ar-table">
            <thead>
              <tr>
                <th>Representative &amp; Academic Email</th>
                <th>Student ID &amp; Dept</th>
                <th>Booking</th>
                <th>Status</th>
                <th className="is-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              {reps.map((rep) => (
                <RepRow
                  key={rep.id}
                  rep={rep}
                  options={options}
                  onEdit={() => setFormRep(rep)}
                  onSuspend={() => {
                    setActionError("");
                    setSuspendTarget(rep);
                  }}
                  onReinstate={() => handleReinstate(rep)}
                  onDelete={() => {
                    setActionError("");
                    setDeleteTarget(rep);
                  }}
                />
              ))}
              {!loading && reps.length === 0 && (
                <tr>
                  <td colSpan={5} className="ar-table-empty">
                    {query || tab !== "all"
                      ? "No representatives match this search or filter."
                      : "No course representatives yet. Use “Add Representative” to add the first one."}
                  </td>
                </tr>
              )}
              {loading && reps.length === 0 && (
                <tr>
                  <td colSpan={5} className="ar-table-empty">Loading representatives...</td>
                </tr>
              )}
            </tbody>
          </table>
        </div>

        <div className="ar-table-footer">
          <span>
            {data && data.total
              ? `Displaying ${first}–${last} of ${data.total} representatives`
              : "No representatives to display"}
          </span>
          {data && data.pages > 1 && (
            <Pagination page={data.page} pages={data.pages} onChange={setPage} />
          )}
        </div>
      </section>

      {formRep !== undefined && options && (
        <RepFormModal
          rep={formRep}
          options={options}
          onClose={() => setFormRep(undefined)}
          onSaved={done}
          onApiError={onApiError}
        />
      )}

      {suspendTarget && (
        <SuspendDialog
          rep={suspendTarget}
          busy={actionBusy}
          error={actionError}
          onClose={() => setSuspendTarget(null)}
          onConfirm={(reason) => runAction(() => suspendRep(suspendTarget.id, reason))}
        />
      )}

      {deleteTarget && (
        <ConfirmDialog
          title="Delete Representative Account"
          icon="delete"
          danger
          message={`Permanently delete ${deleteTarget.full_name}'s account (${deleteTarget.student_id})? This cannot be undone.`}
          confirmLabel="Delete Account"
          busy={actionBusy}
          error={actionError}
          onClose={() => setDeleteTarget(null)}
          onConfirm={() => runAction(() => deleteRep(deleteTarget.id))}
        />
      )}
    </div>
  );
}

function Stat({ label, value, icon, tone = "navy", note }) {
  return (
    <div className={`ar-card ar-stat is-${tone}`}>
      <div className="ar-stat-top">
        <span className="ar-stat-label">{label}</span>
        <span className="ar-stat-icon"><Icon name={icon} size={16} /></span>
      </div>
      <span className="ar-stat-value">{String(value).padStart(2, "0")}</span>
      {note && <span className="ar-stat-note">{note}</span>}
    </div>
  );
}

function RepRow({ rep, options, onEdit, onSuspend, onReinstate, onDelete }) {
  const departments = options?.departments || [];
  const cohorts = options?.cohorts || [];
  const tag = options
    ? `${optionLabel(departments, rep.department_code, "short")} ${optionLabel(cohorts, rep.cohort_code, "short")}`
    : "";

  return (
    <tr className={`is-${rep.status}`}>
      <td>
        <div className="ar-rep">
          <div className={`ar-rep-avatar is-${rep.status}`}>{initials(rep.full_name)}</div>
          <div className="ar-rep-text">
            <div className="ar-rep-name-row">
              <span className="ar-rep-name">{rep.full_name}</span>
              {tag && <span className="ar-rep-tag">{tag}</span>}
            </div>
            <span className="ar-rep-email">{rep.email}</span>
          </div>
        </div>
      </td>
      <td>
        <div className="ar-rep-id">
          <span className="ar-mono">{rep.student_id}</span>
          <span className="ar-rep-dept">{optionLabel(departments, rep.department_code)}</span>
        </div>
      </td>
      <td>
        <span className="ar-mono ar-bookings">
          {rep.bookings} {rep.bookings === 1 ? "booking" : "bookings"}
        </span>
      </td>
      <td>
        <span className={`ar-status is-${rep.status}`} title={rep.suspension_reason || undefined}>
          <span className="ar-status-dot" />
          {STATUS_LABELS[rep.status] || rep.status}
        </span>
        {rep.status === "suspended" && rep.suspension_reason && (
          <span className="ar-status-reason">{rep.suspension_reason}</span>
        )}
      </td>
      <td className="is-right">
        <div className="ar-row-actions">
          <IconButton icon="edit_note" label="Edit privileges" onClick={onEdit} />
          {rep.status === "active" && (
            <IconButton icon="block" label="Suspend account" tone="danger" onClick={onSuspend} />
          )}
          {rep.status === "suspended" && (
            <IconButton icon="lock_reset" label="Reinstate privileges" tone="amber" onClick={onReinstate} />
          )}
          <IconButton icon="delete" label="Delete account" tone="danger" onClick={onDelete} />
        </div>
      </td>
    </tr>
  );
}

function IconButton({ icon, label, tone = "", onClick }) {
  return (
    <button type="button" className={`ar-icon-button ${tone ? "is-" + tone : ""}`}
      title={label} aria-label={label} onClick={onClick}>
      <Icon name={icon} size={18} />
    </button>
  );
}

function SuspendDialog({ rep, busy, error, onClose, onConfirm }) {
  const [reason, setReason] = useState("");
  return (
    <Modal title="Suspend Representative" icon="block" tone="danger" size="sm" onClose={busy ? () => {} : onClose}>
      <form
        className="ar-form"
        onSubmit={(e) => {
          e.preventDefault();
          onConfirm(reason.trim());
        }}
      >
        <p className="ar-dialog-text">
          {rep.full_name} will lose booking access until reinstated.
        </p>
        <div className="ar-field">
          <div className="ar-field-label-row">
            <label htmlFor="suspend-reason">Reason</label>
            <span className="ar-field-aside">Optional</span>
          </div>
          <textarea id="suspend-reason" className="ar-textarea" rows={3} maxLength={255}
            value={reason} onChange={(e) => setReason(e.target.value)} autoFocus
            placeholder="e.g. Repeated no-shows for booked halls" />
        </div>
        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={busy}>Cancel</button>
          <button type="submit" className="ar-btn is-danger" disabled={busy}>
            {busy ? "Suspending..." : "Suspend"}
          </button>
        </div>
      </form>
    </Modal>
  );
}

export default UserManagementPage;
