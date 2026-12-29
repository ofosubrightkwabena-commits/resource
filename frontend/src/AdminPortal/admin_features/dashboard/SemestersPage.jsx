import { useCallback, useEffect, useState } from "react";
import { listTerms, createTerm, updateTerm, setCurrentTerm, deleteTerm } from "../../services/portalApi";
import { Icon, errorText } from "./shared";
import { Modal, ConfirmDialog } from "./Overlay";
import { Field } from "./ProfileDrawer";

// "2026-09-01" -> "1 Sep 2026"
function formatDate(value) {
  const d = new Date(`${value}T00:00:00`);
  return Number.isNaN(d.getTime()) ? value : d.toLocaleDateString(undefined, { day: "numeric", month: "short", year: "numeric" });
}

// Where the semester sits relative to today (separate from which one is current).
function phase(term, today) {
  if (term.end_date < today) return { label: "Ended", tone: "ended" };
  if (term.start_date > today) return { label: "Upcoming", tone: "pending" };
  return { label: "In progress", tone: "active" };
}

// Add / edit a semester: name, start date, end date.
function SemesterForm({ term, onClose, onSaved, onApiError }) {
  const editing = Boolean(term);
  const [name, setName] = useState(term?.name || "");
  const [start, setStart] = useState(term?.start_date || "");
  const [end, setEnd] = useState(term?.end_date || "");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  async function handleSubmit(event) {
    event.preventDefault();
    setError("");
    if (name.trim().length < 3) return setError("Enter the semester's name, e.g. 2026/2027 Semester 2.");
    if (!start || !end) return setError("Enter the start date and the end date.");
    if (end <= start) return setError("The end date must be after the start date.");

    setSaving(true);
    try {
      const values = { name: name.trim(), startDate: start, endDate: end };
      const result = editing ? await updateTerm(term.id, values) : await createTerm(values);
      onSaved(result.message);
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
      setSaving(false);
    }
  }

  return (
    <Modal title={editing ? "Edit Semester" : "Add Semester"} icon={editing ? "edit_calendar" : "calendar_add_on"}
      onClose={saving ? () => {} : onClose}>
      <form className="ar-form" onSubmit={handleSubmit} noValidate>
        <Field label="Semester Name" icon="school" htmlFor="term-name">
          <input id="term-name" type="text" value={name} maxLength={60} autoFocus
            placeholder="e.g. 2026/2027 Semester 2" onChange={(e) => setName(e.target.value)} />
        </Field>
        <div className="ar-form-grid">
          <Field label="Start Date" htmlFor="term-start" mono>
            <input id="term-start" type="date" value={start} onChange={(e) => setStart(e.target.value)} />
          </Field>
          <Field label="End Date" htmlFor="term-end" mono>
            <input id="term-end" type="date" value={end} min={start || undefined} onChange={(e) => setEnd(e.target.value)} />
          </Field>
        </div>
        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={saving}>Cancel</button>
          <button type="submit" className="ar-btn is-primary" disabled={saving}>
            {saving ? "Saving..." : editing ? "Save Changes" : "Add Semester"}
          </button>
        </div>
      </form>
    </Modal>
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

// Semester setup: add semesters with their start and end dates, and choose the current one.
function SemestersPage({ onApiError }) {
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [notice, setNotice] = useState("");
  const [formTerm, setFormTerm] = useState(undefined); // undefined = closed, null = add, term = edit
  const [currentTarget, setCurrentTarget] = useState(null);
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  const load = useCallback(() => {
    listTerms().then(
      (result) => {
        setData(result);
        setLoadError("");
        setLoading(false);
      },
      (error) => {
        if (!onApiError(error)) setLoadError(errorText(error));
        setLoading(false);
      }
    );
  }, [onApiError]);

  useEffect(() => {
    load();
  }, [load]);

  // Success messages fade after a few seconds.
  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(""), 6000);
    return () => clearTimeout(timer);
  }, [notice]);

  function done(message) {
    setNotice(message);
    setFormTerm(undefined);
    setCurrentTarget(null);
    setDeleteTarget(null);
    setActionError("");
    load();
  }

  async function runAction(action) {
    setBusy(true);
    setActionError("");
    try {
      const result = await action();
      done(result.message);
    } catch (error) {
      if (!onApiError(error)) setActionError(errorText(error));
    } finally {
      setBusy(false);
    }
  }

  const terms = data?.terms || [];
  const today = data?.today || "";
  const current = terms.find((t) => t.is_current);

  return (
    <div className="ar-page">
      <section className="ar-card ar-page-head">
        <div className="ar-page-head-text">
          <h1>Semester Setup</h1>
          <p>Set each semester's start and end dates, and choose the current one. Timetables and free halls belong to a semester.</p>
        </div>
        <button type="button" className="ar-btn is-primary is-large" onClick={() => setFormTerm(null)}>
          <Icon name="calendar_add_on" size={19} />
          <span>Add Semester</span>
        </button>
        <span className="ar-page-head-seal" aria-hidden="true">
          <Icon name="date_range" size={160} />
        </span>
      </section>

      <section className="ar-card ar-term-current" aria-label="Current semester">
        <Icon name="event_available" size={20} />
        {loading ? (
          <span>Loading…</span>
        ) : current ? (
          <span>
            Current semester: <strong>{current.name}</strong> ({formatDate(current.start_date)} – {formatDate(current.end_date)})
          </span>
        ) : (
          <span>No current semester. Reps can't book halls until one is made current.</span>
        )}
      </section>

      {notice && <p className="ar-dash-banner is-success" role="status">{notice}</p>}
      {loadError && <p className="ar-dash-banner is-error" role="alert">{loadError}</p>}

      <section className="ar-card ar-table-card">
        <div className="ar-table-scroll">
          <table className="ar-table">
            <thead>
              <tr>
                <th>Semester</th>
                <th>Dates</th>
                <th>Status</th>
                <th>Timetables</th>
                <th className="is-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              {terms.map((term) => {
                const look = phase(term, today);
                return (
                  <tr key={term.id}>
                    <td>
                      <span className="ar-term-name">{term.name}</span>
                      {term.is_current && <span className="ar-term-badge">CURRENT</span>}
                    </td>
                    <td className="ar-mono">{formatDate(term.start_date)} – {formatDate(term.end_date)}</td>
                    <td>
                      <span className={`ar-status is-${look.tone}`}>
                        <span className="ar-status-dot" />
                        {look.label}
                      </span>
                    </td>
                    <td className="ar-mono">{term.timetables}</td>
                    <td className="is-right">
                      <div className="ar-row-actions">
                        <IconButton icon="edit_calendar" label={`Edit ${term.name}`} onClick={() => setFormTerm(term)} />
                        {!term.is_current && (
                          <IconButton icon="check_circle" label={`Make ${term.name} current`} tone="amber"
                            onClick={() => { setActionError(""); setCurrentTarget(term); }} />
                        )}
                        {!term.is_current && term.timetables === 0 && (
                          <IconButton icon="delete" label={`Delete ${term.name}`} tone="danger"
                            onClick={() => { setActionError(""); setDeleteTarget(term); }} />
                        )}
                      </div>
                    </td>
                  </tr>
                );
              })}
              {!loading && terms.length === 0 && (
                <tr>
                  <td colSpan={5} className="ar-table-empty">No semesters yet. Use “Add Semester” to add the first one.</td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </section>

      {formTerm !== undefined && (
        <SemesterForm term={formTerm} onClose={() => setFormTerm(undefined)} onSaved={done} onApiError={onApiError} />
      )}

      {currentTarget && (
        <ConfirmDialog
          title="Make Semester Current"
          icon="check_circle"
          message={`Make ${currentTarget.name} the current semester? The rep app will use it from now on: its timetables decide which halls are free${
            currentTarget.timetables === 0 ? ". It has no timetables yet, so every hall will show as free until timetables are uploaded" : ""
          }.`}
          confirmLabel="Make Current"
          busy={busy}
          error={actionError}
          onClose={() => setCurrentTarget(null)}
          onConfirm={() => runAction(() => setCurrentTerm(currentTarget.id))}
        />
      )}

      {deleteTarget && (
        <ConfirmDialog
          title="Delete Semester"
          icon="delete"
          danger
          message={`Delete ${deleteTarget.name}? This cannot be undone.`}
          confirmLabel="Delete Semester"
          busy={busy}
          error={actionError}
          onClose={() => setDeleteTarget(null)}
          onConfirm={() => runAction(() => deleteTerm(deleteTarget.id))}
        />
      )}
    </div>
  );
}

export default SemestersPage;
