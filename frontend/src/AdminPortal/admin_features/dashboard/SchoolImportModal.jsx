import { useState } from "react";
import { previewSchoolTimetable, saveSchoolTimetable } from "../../services/portalApi";
import { Modal } from "./Overlay";
import { errorText, formatDateTime } from "./shared";

const MAX_MB = 5;

function plural(n, one, many = `${one}s`) {
  return `${n} ${n === 1 ? one : many}`;
}

// "Import school timetable": the admin chooses the school's timetable page (the .html
// file FET exports, one table per class group), sees what would be saved, and saves it.
// Optional; see backend/shared/school_timetable.php.
function SchoolImportModal({ semesterName, onApiError, onClose, onSaved }) {
  const [file, setFile] = useState(null);
  const [preview, setPreview] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const choose = (event) => {
    setError("");
    setFile(event.target.files?.[0] ?? null);
  };

  const read = async () => {
    if (!file || busy) return;
    if (file.size > MAX_MB * 1024 * 1024) {
      setError(`The file is too large. The limit is ${MAX_MB} MB.`);
      return;
    }
    setBusy(true);
    setError("");
    try {
      const html = await file.text();
      setPreview(await previewSchoolTimetable(html, file.name));
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const save = async () => {
    setBusy(true);
    setError("");
    try {
      const result = await saveSchoolTimetable(preview.upload_id);
      onSaved(result);
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
      setBusy(false);
    }
  };

  const close = busy ? () => {} : onClose;

  if (!preview) {
    return (
      <Modal title="Import School Timetable" icon="upload_file" onClose={close}>
        <div className="ar-form">
          <p className="ar-dialog-text">
            Choose the school's timetable page for {semesterName}: the .html file exported from the timetable
            program (FET), with one table per class group, up to {MAX_MB} MB. It is read on this server.
          </p>
          <p className="ar-form-hint">
            Nothing changes until you check what was read and save it. Importing is optional: without it, reps
            keep uploading screenshots as before.
          </p>
          <div className="ar-field">
            <label htmlFor="school-file">Timetable file</label>
            <input id="school-file" type="file" accept=".html,.htm,text/html" onChange={choose} disabled={busy} />
          </div>
          {error && <p className="ar-form-error" role="alert">{error}</p>}
          <div className="ar-form-actions">
            <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={busy}>Cancel</button>
            <button type="button" className="ar-btn is-primary" onClick={read} disabled={!file || busy}>
              {busy ? "Reading..." : "Read file"}
            </button>
          </div>
        </div>
      </Modal>
    );
  }

  const s = preview.summary;
  const newVenues = s.venues.filter((v) => !v.found);
  const hidden = s.venues.filter((v) => v.hidden);
  const skipped = [
    s.no_venue > 0 && `${plural(s.no_venue, "lecture row")} with no venue`,
    s.weekend_skipped > 0 && `${plural(s.weekend_skipped, "weekend lecture")}`,
    s.invalid > 0 && `${plural(s.invalid, "row")} with no day or times`,
  ].filter(Boolean);

  return (
    <Modal title="Import School Timetable" icon="upload_file" onClose={close} size="lg">
      <div className="ar-form ar-school-preview">
        <p className="ar-dialog-text">
          <strong>{preview.file_name}</strong> for {preview.semester_name}: {plural(s.classes, "class group")},{" "}
          {plural(s.lectures, "lecture")} a week ({s.shared_lectures} shared by several classes).
        </p>
        {preview.replaces && (
          <p className="ar-form-hint">
            This replaces the school timetable saved on {formatDateTime(preview.replaces.imported_at)} ({plural(preview.replaces.classes, "class group")}).
            Reps whose class group is in both files keep it.
          </p>
        )}

        <h3 className="ar-school-subhead">Periods after saving</h3>
        <p className="ar-dialog-text">
          {s.periods.map((p) => `${p.start}–${p.end}`).join(", ")}. Lectures at other hours block every period they overlap.
        </p>

        <h3 className="ar-school-subhead">
          Venues: {plural(s.venues.length, "hall")}, {newVenues.length} new
        </h3>
        <div className="ar-table-scroll ar-school-venues">
          <table className="ar-table">
            <thead>
              <tr><th>Block</th><th>Floor</th><th>Hall</th><th>Lectures</th><th>On the Halls page</th></tr>
            </thead>
            <tbody>
              {s.venues.map((v) => (
                <tr key={`${v.block}|${v.hall}`}>
                  <td>{v.block}</td>
                  <td>{v.floor || "—"}</td>
                  <td>{v.hall}</td>
                  <td className="ar-mono">{v.lectures}</td>
                  <td>
                    {v.found ? "Already there" : "Will be added"}
                    {v.hidden && <span className="ar-chip is-revoked ar-school-chip">Restricted</span>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {newVenues.length > 0 && (
          <p className="ar-form-hint">
            New halls are added open for booking, with their block and floor taken from the name; rooms with no
            block go under OTHER ROOMS. Restrict any that shouldn't be booked on the Halls page.
          </p>
        )}
        {hidden.length > 0 && (
          <p className="ar-form-hint">
            {plural(hidden.length, "hall")} {hidden.length === 1 ? "is" : "are"} in a restricted block, floor or hall, so{" "}
            {hidden.length === 1 ? "it" : "they"} won't show in Browse Halls.
          </p>
        )}

        {(skipped.length > 0 || s.empty_classes.length > 0 || s.warnings.length > 0) && (
          <>
            <h3 className="ar-school-subhead">Left out</h3>
            <ul className="ar-school-list">
              {skipped.length > 0 && <li>Not saved: {skipped.join(", ")}.</li>}
              {s.empty_classes.length > 0 && (
                <li>
                  {plural(s.empty_classes.length, "class group")} {s.empty_classes.length === 1 ? "has" : "have"} no lectures:{" "}
                  {s.empty_classes.join(", ")}.
                </li>
              )}
              {s.warnings.map((w) => <li key={w}>{w}</li>)}
              {s.more_warnings > 0 && <li>…and {plural(s.more_warnings, "more note")}.</li>}
            </ul>
          </>
        )}

        <h3 className="ar-school-subhead">When you save</h3>
        <ul className="ar-school-list">
          <li>This file becomes the only timetable for {preview.semester_name}. Reps' screenshots stop counting (they stay stored).</li>
          <li>Reps choose their class group at their next sign-in instead of uploading; a group is suggested from their screenshot.</li>
          <li>Passed-on lectures move to the same lecture here; the others are removed and their reps are told.</li>
          <li>"Calculate free halls" becomes clickable at once. Today's bookings stay as they are.</li>
        </ul>

        {error && <p className="ar-form-error" role="alert">{error}</p>}
        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={() => { setPreview(null); setFile(null); setError(""); }} disabled={busy}>
            Choose another file
          </button>
          <button type="button" className="ar-btn is-primary" onClick={save} disabled={busy}>
            {busy ? "Saving..." : "Save school timetable"}
          </button>
        </div>
      </div>
    </Modal>
  );
}

export default SchoolImportModal;
