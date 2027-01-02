import { useCallback, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { apiRequest } from '../services/api';
import './accountsettings.css';

const MIN_PASSWORD_LENGTH = 8; // same rule as the backend

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

// Inline success / error line under a form.
function FormMessage({ message }) {
  if (!message) return null;
  return (
    <p
      className={`account-message account-message--${message.type}`}
      role={message.type === 'error' ? 'alert' : 'status'}
    >
      {message.text}
    </p>
  );
}

function ReadOnlyField({ label, value }) {
  return (
    <div className="account-readonly">
      <dt>{label}</dt>
      <dd>{value || '—'}</dd>
    </div>
  );
}

function formatSavedDate(value) {
  if (!value) return '';
  const date = new Date(`${value.replace(' ', 'T')}Z`); // stored in UTC
  return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

// The rep's timetable for this semester, and the way to replace it (on the onboarding page).
function TimetableSection() {
  const [state, setState] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(() => apiRequest('timetable-state').then(
    (data) => setState(data),
    (err) => setError(err.message),
  ), []);

  useEffect(() => {
    load();
  }, [load]);

  if (error) return <FormMessage message={{ type: 'error', text: error }} />;
  if (!state) return <p className="account-hint">Loading…</p>;
  if (!state.semester) {
    return <p className="account-hint">There is no active semester, so there is no timetable to replace.</p>;
  }

  const current = state.current;
  if (state.school_timetable) {
    // The admin imported the school's timetable: the rep's lectures come from their class group.
    return (
      <div className="account-form">
        <dl className="account-readonly-list">
          <ReadOnlyField label="Semester" value={state.semester_name} />
          <ReadOnlyField label="Class group" value={current?.class_group ?? null} />
          <ReadOnlyField label="Lectures" value={current ? String(current.lectures) : null} />
        </dl>
        <p className="account-hint">
          Your lectures come from the school's timetable. If you picked the wrong class group, change it;
          lectures you passed on that the new group doesn't have are taken off Pass it on.
        </p>
        <button
          type="button"
          className="account-button"
          onClick={() => window.location.assign('/public/onboard.html?replace=1')}
        >
          Change class group
        </button>
      </div>
    );
  }

  const left = state.uploads_left_today;
  return (
    <div className="account-form">
      <dl className="account-readonly-list">
        <ReadOnlyField label="Semester" value={state.semester_name} />
        <ReadOnlyField label="Lectures" value={current ? String(current.lectures) : null} />
        <ReadOnlyField label="Saved" value={current ? formatSavedDate(current.saved_at) : null} />
      </dl>
      <p className="account-hint">
        If your class timetable changes, upload a new screenshot. It replaces this one once you save it,
        and lectures you passed on from the old one are taken off Pass it on.
      </p>
      {left === 0 && <p className="account-hint">You've used today's uploads. You can replace it tomorrow.</p>}
      <button
        type="button"
        className="account-button"
        disabled={left === 0}
        onClick={() => window.location.assign('/public/onboard.html?replace=1')}
      >
        Replace timetable
      </button>
    </div>
  );
}

function ContactForm({ rep, onRepChange }) {
  const [phone, setPhone] = useState(rep.phone ?? '');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState(null);
  const unchanged = phone.trim() === (rep.phone ?? '');

  async function handleSubmit(event) {
    event.preventDefault();
    setBusy(true);
    setMessage(null);
    try {
      const data = await apiRequest('update-profile', { method: 'POST', body: { phone: phone.trim() } });
      onRepChange(data.rep);
      setPhone(data.rep.phone ?? '');
      setMessage({ type: 'success', text: data.rep.phone ? 'Phone number saved.' : 'Phone number removed.' });
    } catch (error) {
      setMessage({ type: 'error', text: error.message });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="account-form" onSubmit={handleSubmit} noValidate>
      <label className="account-field">
        <span>Phone number</span>
        <input
          type="tel"
          name="phone"
          autoComplete="tel"
          inputMode="tel"
          placeholder="e.g. 024 123 4567"
          value={phone}
          onChange={(event) => setPhone(event.target.value)}
          disabled={busy}
        />
      </label>
      <FormMessage message={message} />
      <button type="submit" className="account-button" disabled={busy || unchanged}>
        {busy ? 'Saving…' : 'Save phone number'}
      </button>
    </form>
  );
}

function PasswordForm({ rep }) {
  const [fields, setFields] = useState({ current: '', next: '', confirm: '' });
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState(null);

  const update = (name) => (event) => setFields((previous) => ({ ...previous, [name]: event.target.value }));

  function validate() {
    if (!fields.current || !fields.next || !fields.confirm) return 'Fill in all three password fields.';
    if (fields.next.length < MIN_PASSWORD_LENGTH) return `The new password must be at least ${MIN_PASSWORD_LENGTH} characters long.`;
    if (fields.next !== fields.confirm) return "The new passwords don't match.";
    if (fields.next === fields.current) return 'The new password must be different from the current one.';
    return null;
  }

  async function handleSubmit(event) {
    event.preventDefault();
    const problem = validate();
    if (problem) {
      setMessage({ type: 'error', text: problem });
      return;
    }
    setBusy(true);
    setMessage(null);
    try {
      await apiRequest('change-password', {
        method: 'POST',
        body: { current_password: fields.current, new_password: fields.next },
      });
      setFields({ current: '', next: '', confirm: '' });
      setMessage({ type: 'success', text: 'Password changed.' });
    } catch (error) {
      setMessage({ type: 'error', text: error.message });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="account-form" onSubmit={handleSubmit} noValidate>
      {/* Lets password managers link the new password to this account. */}
      <input type="email" name="username" autoComplete="username" value={rep.email ?? ''} readOnly hidden />
      <label className="account-field">
        <span>Current password</span>
        <input type="password" name="current_password" autoComplete="current-password" value={fields.current} onChange={update('current')} disabled={busy} />
      </label>
      <label className="account-field">
        <span>New password</span>
        <input type="password" name="new_password" autoComplete="new-password" value={fields.next} onChange={update('next')} disabled={busy} aria-describedby="account-password-hint" />
      </label>
      <p id="account-password-hint" className="account-hint">At least {MIN_PASSWORD_LENGTH} characters.</p>
      <label className="account-field">
        <span>Confirm new password</span>
        <input type="password" name="confirm_password" autoComplete="new-password" value={fields.confirm} onChange={update('confirm')} disabled={busy} />
      </label>
      <FormMessage message={message} />
      <button type="submit" className="account-button" disabled={busy}>
        {busy ? 'Changing…' : 'Change password'}
      </button>
    </form>
  );
}

/**
 * Account settings panel that slides in from the left.
 * Reps can update their phone number and password. Name, email, student ID,
 * department and cohort are managed by the admin, and there is deliberately
 * no way to delete the account.
 *
 * `sessionKey` should change each time the panel opens, so the forms start clean.
 */
function AccountSettings({ open, onClose, rep, onRepChange, sessionKey }) {
  const panelRef = useRef(null);
  const onCloseRef = useRef(onClose);

  useEffect(() => {
    onCloseRef.current = onClose;
  }, [onClose]);

  // While open: focus the panel, close on Escape, keep Tab inside, stop the page scrolling.
  useEffect(() => {
    if (!open) return undefined;
    const panel = panelRef.current;
    const previouslyFocused = document.activeElement;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    panel?.focus();

    function handleKeyDown(event) {
      if (event.key === 'Escape') {
        event.preventDefault();
        onCloseRef.current();
        return;
      }
      if (event.key !== 'Tab' || !panel) return;
      const focusable = [...panel.querySelectorAll(FOCUSABLE)];
      if (focusable.length === 0) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && (document.activeElement === first || document.activeElement === panel)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }

    document.addEventListener('keydown', handleKeyDown);
    return () => {
      document.removeEventListener('keydown', handleKeyDown);
      document.body.style.overflow = previousOverflow;
      if (previouslyFocused instanceof HTMLElement) previouslyFocused.focus();
    };
  }, [open]);

  // Rendered into <body> so no parent's layout or stacking can cover it.
  return createPortal(
    <div className={open ? 'account-settings account-settings--open' : 'account-settings'}>
      <div className="account-backdrop" onClick={onClose} aria-hidden="true" />
      <section
        ref={panelRef}
        className="account-panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="account-settings-title"
        tabIndex={-1}
      >
        <header className="account-header">
          <div>
            <p className="account-eyebrow">COURSE REP ACCOUNT</p>
            <h2 id="account-settings-title">Account Settings</h2>
          </div>
          <button type="button" className="account-close" onClick={onClose} aria-label="Close account settings">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
          </button>
        </header>

        {rep ? (
          <div className="account-body" key={sessionKey}>
            <section className="account-section" aria-labelledby="account-profile-heading">
              <h3 id="account-profile-heading">Profile</h3>
              <dl className="account-readonly-list">
                <ReadOnlyField label="Full name" value={rep.full_name} />
                <ReadOnlyField label="Student ID" value={rep.student_id} />
                <ReadOnlyField label="Email" value={rep.email} />
                <ReadOnlyField label="Department" value={rep.department_name} />
                <ReadOnlyField label="Cohort" value={rep.cohort_name} />
              </dl>
              <p className="account-hint">These details are managed by the admin. Contact them if anything is wrong.</p>
            </section>

            <section className="account-section" aria-labelledby="account-timetable-heading">
              <h3 id="account-timetable-heading">Class timetable</h3>
              {open && <TimetableSection />}
            </section>

            <section className="account-section" aria-labelledby="account-contact-heading">
              <h3 id="account-contact-heading">Contact</h3>
              <ContactForm rep={rep} onRepChange={onRepChange} />
            </section>

            <section className="account-section" aria-labelledby="account-password-heading">
              <h3 id="account-password-heading">Change password</h3>
              <PasswordForm rep={rep} />
            </section>
          </div>
        ) : (
          <div className="account-body">
            <p className="account-message account-message--error" role="alert">
              Your account details couldn't be loaded. Reload the page and try again.
            </p>
          </div>
        )}
      </section>
    </div>,
    document.body
  );
}

export default AccountSettings;
