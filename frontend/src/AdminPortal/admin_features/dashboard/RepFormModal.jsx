import { useState } from "react";
import { createRep, updateRep } from "../../services/portalApi";
import { Modal } from "./Overlay";
import { Field } from "./ProfileDrawer";
import { errorText } from "./shared";

// "Add Authorized Course Rep" form. With a rep passed in, it edits that rep.
// Departments and cohorts come from the backend config. When adding, the admin
// sets the rep's first password; when editing, a new password is optional.

// 10 characters without look-alikes (no 0/O, 1/l/I), easy to read out to a rep.
function generatePassword() {
  const alphabet = "ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789";
  const values = crypto.getRandomValues(new Uint32Array(10));
  return Array.from(values, (v) => alphabet[v % alphabet.length]).join("");
}
function RepFormModal({ rep, options, onClose, onSaved, onApiError }) {
  const editing = Boolean(rep);
  const domain = options.repEmailDomain;
  const [fullName, setFullName] = useState(rep?.full_name || "");
  const [studentId, setStudentId] = useState(rep?.student_id || "");
  const [email, setEmail] = useState(rep?.email || "");
  // While true, the email follows the student ID (index number @ domain).
  const [emailAuto, setEmailAuto] = useState(!editing);
  const [cohortCode, setCohortCode] = useState(
    rep?.cohort_code || options.cohorts[0]?.code || ""
  );
  const [departmentCode, setDepartmentCode] = useState(
    rep?.department_code || options.departments[0]?.code || ""
  );
  const [password, setPassword] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  // A rep whose department or cohort was removed from the config keeps it in
  // the list until changed, so editing other fields doesn't fail.
  const departments = withCurrent(options.departments, rep?.department_code);
  const cohorts = withCurrent(options.cohorts, rep?.cohort_code);

  function handleStudentId(value) {
    const cleaned = value.toUpperCase().replace(/\s+/g, "");
    setStudentId(cleaned);
    if (emailAuto) setEmail(cleaned ? `${cleaned.toLowerCase()}@${domain}` : "");
  }

  async function handleSubmit(event) {
    event.preventDefault();
    setError("");

    const minLength = options.repMinPasswordLength;
    if (fullName.trim().length < 2) return setError("Enter the representative's full name.");
    if (!studentId) return setError("Enter the representative's student ID.");
    if (!email.toLowerCase().endsWith(`@${domain}`))
      return setError(`The email must end in @${domain}.`);
    if (!editing && !password)
      return setError("Set a first password for the representative.");
    if (password && password.length < minLength)
      return setError(`The password must be at least ${minLength} characters long.`);

    const values = {
      fullName: fullName.trim(),
      studentId,
      email: email.trim().toLowerCase(),
      departmentCode,
      cohortCode,
      password,
    };

    setSaving(true);
    try {
      const result = editing ? await updateRep(rep.id, values) : await createRep(values);
      onSaved(result.message);
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
      setSaving(false);
    }
  }

  return (
    <Modal
      title={editing ? "Edit Course Rep Privileges" : "Add Authorized Course Rep"}
      icon={editing ? "edit_note" : "person_add"}
      onClose={saving ? () => {} : onClose}
    >
      <form className="ar-form" onSubmit={handleSubmit} noValidate>
        <Field label="Representative Full Name" icon="badge" htmlFor="rep-name">
          <input id="rep-name" type="text" value={fullName} maxLength={120} autoFocus
            placeholder="e.g. Kofi Boateng Mensah"
            onChange={(e) => setFullName(e.target.value)} />
        </Field>

        <div className="ar-form-grid">
          <Field label="Student ID Number" htmlFor="rep-id" mono>
            <input id="rep-id" type="text" value={studentId} maxLength={30}
              placeholder="109XXXX456"
              onChange={(e) => handleStudentId(e.target.value)} />
          </Field>
          <div className="ar-field">
            <label htmlFor="rep-cohort">Academic Cohort</label>
            <select id="rep-cohort" className="ar-select" value={cohortCode}
              onChange={(e) => setCohortCode(e.target.value)}>
              {cohorts.map((c) => (
                <option key={c.code} value={c.code}>{c.name}</option>
              ))}
            </select>
          </div>
        </div>

        <Field
          label="Institutional Email"
          icon="mail"
          htmlFor="rep-email"
          aside={emailAuto ? "Filled from student ID" : null}
        >
          <input id="rep-email" type="email" value={email} maxLength={254}
            placeholder={`1*****45@${domain}`}
            onChange={(e) => {
              setEmailAuto(false);
              setEmail(e.target.value);
            }} />
        </Field>

        <div className="ar-field">
          <label htmlFor="rep-dept">Assigned Department</label>
          <select id="rep-dept" className="ar-select" value={departmentCode}
            onChange={(e) => setDepartmentCode(e.target.value)}>
            {departments.map((d) => (
              <option key={d.code} value={d.code}>{d.name}</option>
            ))}
          </select>
        </div>

        {/* Shown as text: the admin reads it out or hands it to the rep. */}
        <Field
          label={editing ? "New Password" : "First Password"}
          icon="key"
          htmlFor="rep-password"
          mono
          aside={editing ? "Leave blank to keep the current one" : `At least ${options.repMinPasswordLength} characters`}
        >
          <input id="rep-password" type="text" value={password} maxLength={72}
            autoComplete="new-password" spellCheck={false}
            placeholder={editing ? "Unchanged" : "Type or generate one"}
            onChange={(e) => setPassword(e.target.value)} />
        </Field>
        <button type="button" className="ar-btn is-outline is-small" onClick={() => setPassword(generatePassword())}>
          Generate password
        </button>

        {error && <p className="ar-form-error" role="alert">{error}</p>}

        <div className="ar-form-actions">
          <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={saving}>
            Cancel
          </button>
          <button type="submit" className="ar-btn is-primary" disabled={saving}>
            {saving ? "Saving..." : editing ? "Save Changes" : "Add REP"}
          </button>
        </div>
      </form>
    </Modal>
  );
}

function withCurrent(list, code) {
  if (!code || list.some((item) => item.code === code)) return list;
  return [...list, { code, name: `${code} (not listed)`, short: code }];
}

export default RepFormModal;
