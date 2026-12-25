import { useEffect, useState } from "react";
import { getProfile, updateProfile } from "../../services/portalApi";
import { Icon, errorText, initials } from "./shared";

const MIN_PASSPHRASE_LENGTH = 12;

// Right-side slide-over: the signed-in admin views and edits their details.
// Email and role are read-only; a new passphrase needs the current one.
function ProfileDrawer({ open, onClose, onApiError, onSaved }) {
  const [mounted, setMounted] = useState(open);
  const [visible, setVisible] = useState(false);
  const [profile, setProfile] = useState(null);
  const [fullName, setFullName] = useState("");
  const [staffId, setStaffId] = useState("");
  const [currentPassword, setCurrentPassword] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  // Mount, then slide in on the next frame; slide out, then unmount.
  useEffect(() => {
    if (open) {
      setMounted(true);
      const frame = requestAnimationFrame(() => setVisible(true));
      return () => cancelAnimationFrame(frame);
    }
    setVisible(false);
    const timer = setTimeout(() => setMounted(false), 300);
    return () => clearTimeout(timer);
  }, [open]);

  // Load fresh details each time it opens.
  useEffect(() => {
    if (!open) return;
    setError("");
    setNotice("");
    setCurrentPassword("");
    setNewPassword("");
    setLoading(true);
    getProfile()
      .then((data) => {
        setProfile(data);
        setFullName(data.full_name || "");
        setStaffId(data.staff_id || "");
      })
      .catch((err) => {
        if (!onApiError(err)) setError(errorText(err));
      })
      .finally(() => setLoading(false));
  }, [open, onApiError]);

  useEffect(() => {
    if (!open) return undefined;
    const onKey = (event) => event.key === "Escape" && !saving && onClose();
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [open, saving, onClose]);

  async function handleSubmit(event) {
    event.preventDefault();
    setError("");
    setNotice("");

    if (newPassword) {
      if (newPassword.length < MIN_PASSPHRASE_LENGTH) {
        setError(`Your new passphrase must be at least ${MIN_PASSPHRASE_LENGTH} characters long.`);
        return;
      }
      if (!currentPassword) {
        setError("Enter your current passphrase to set a new one.");
        return;
      }
    }

    setSaving(true);
    try {
      const result = await updateProfile({
        fullName: fullName.trim(),
        staffId: staffId.trim(),
        currentPassword,
        newPassword,
      });
      setProfile(result.profile);
      setCurrentPassword("");
      setNewPassword("");
      setNotice(result.message);
      onSaved?.(result.profile);
    } catch (err) {
      if (!onApiError(err)) setError(errorText(err));
    } finally {
      setSaving(false);
    }
  }

  if (!mounted) return null;

  return (
    <div className={"ar-overlay" + (visible ? " is-visible" : "")} role="presentation">
      <div className="ar-overlay-backdrop" onClick={() => !saving && onClose()} />
      <aside className="ar-drawer" role="dialog" aria-modal="true" aria-label="Admin profile">
        <div className="ar-panel-head">
          <div className="ar-panel-head-title">
            <div className="ar-panel-head-avatar">
              {initials(profile?.full_name || fullName, profile?.email)}
            </div>
            <div className="ar-panel-head-stack">
              <h2>Admin Profile</h2>
              <span>Registry Account Settings</span>
            </div>
          </div>
          <button type="button" className="ar-panel-close" onClick={onClose} aria-label="Close" disabled={saving}>
            <Icon name="close" size={20} />
          </button>
        </div>

        <form className="ar-form is-drawer" onSubmit={handleSubmit} noValidate>
          {loading && !profile ? (
            <p className="ar-muted-text">Loading your details...</p>
          ) : (
            <>
              <Field label="Full Name" icon="person" htmlFor="profile-name">
                <input id="profile-name" type="text" value={fullName} maxLength={120}
                  placeholder="e.g. Dr. Kwame Mensah"
                  onChange={(e) => setFullName(e.target.value)} />
              </Field>

              <Field label="Institutional Email" icon="mail" htmlFor="profile-email" readOnly>
                <input id="profile-email" type="email" value={profile?.email || ""} readOnly />
              </Field>

              <Field label="Staff ID" icon="badge" htmlFor="profile-staff" mono>
                <input id="profile-staff" type="text" value={staffId} maxLength={40}
                  placeholder="e.g. WIUC-ADM-001"
                  onChange={(e) => setStaffId(e.target.value)} />
              </Field>

              <Field label="Role" icon="shield_person" htmlFor="profile-role" readOnly>
                <input id="profile-role" type="text" value={profile?.role || ""} readOnly />
              </Field>

              <Field label="New Passphrase" icon="lock" htmlFor="profile-new-pass">
                <input id="profile-new-pass" type="password" value={newPassword}
                  autoComplete="new-password" placeholder="Leave blank to keep current"
                  onChange={(e) => setNewPassword(e.target.value)} />
              </Field>

              {newPassword && (
                <Field label="Current Passphrase" icon="key" htmlFor="profile-current-pass">
                  <input id="profile-current-pass" type="password" value={currentPassword}
                    autoComplete="current-password" placeholder="Needed to change your passphrase"
                    onChange={(e) => setCurrentPassword(e.target.value)} />
                </Field>
              )}
            </>
          )}

          {error && <p className="ar-form-error" role="alert">{error}</p>}
          {notice && <p className="ar-form-success" role="status">{notice}</p>}

          <div className="ar-form-actions is-bottom">
            <button type="button" className="ar-btn is-quiet" onClick={onClose} disabled={saving}>
              Cancel
            </button>
            <button type="submit" className="ar-btn is-primary" disabled={saving || !profile}>
              {saving ? "Saving..." : "Save Changes"}
            </button>
          </div>
        </form>
      </aside>
    </div>
  );
}

// Label + icon input row in the drawer and forms.
export function Field({ label, icon, htmlFor, children, readOnly, mono, aside }) {
  return (
    <div className="ar-field">
      <div className="ar-field-label-row">
        <label htmlFor={htmlFor}>{label}</label>
        {aside && <span className="ar-field-aside">{aside}</span>}
      </div>
      <div className={"ar-input" + (icon ? " has-icon" : "") + (readOnly ? " is-readonly" : "") + (mono ? " is-mono" : "")}>
        {icon && <Icon name={icon} size={18} className="ar-input-icon" />}
        {children}
      </div>
    </div>
  );
}

export default ProfileDrawer;
