import { useEffect, useState } from "react";
import {
  authenticateAdmin,
  signupAdmin,
  getAdminSession,
  logoutAdmin,
} from "../services/adminAuth";
import "../admin_styles/AdminSignIn.css";

function InstitutionIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M3 9h18L12 4 3 9Z" />
      <path d="M5 10v8m4-8v8m6-8v8m4-8v8M3 20h18M2 18h20" />
    </svg>
  );
}

function IdIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <rect x="4" y="6" width="16" height="14" rx="2" />
      <path d="M9 6V4h6v2M8 11h8M8 15h5" />
      <circle cx="12" cy="3" r="1" />
    </svg>
  );
}

function KeyIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <circle cx="8" cy="10" r="4" />
      <path d="m11 13 9 0v-3h-3V8h-3l-3 3" />
    </svg>
  );
}

function EyeIcon({ hidden }) {
  return hidden ? (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M3 3l18 18M10.6 10.6a2 2 0 0 0 2.8 2.8" />
      <path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c5 0 8.5 4.5 9.5 7-.4 1-1.3 2.2-2.5 3.3M6.2 6.2C3.9 7.6 2.7 9.7 2.5 12c.7 1.7 2.1 3.5 4.3 4.8A9.8 9.8 0 0 0 12 19c.8 0 1.6-.1 2.3-.3" />
    </svg>
  ) : (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M2.5 12S6 5 12 5s9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7Z" />
      <circle cx="12" cy="12" r="3" />
    </svg>
  );
}

function ArrowIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M5 12h13m-6-6 6 6-6 6" />
    </svg>
  );
}

function isInstitutionalEmail(value) {
  // Keep the institutional domain rule currently used by this component.
  // PHP must enforce the authoritative account policy independently.
  return /^[^\s@]+@wiuc-ghana\.edu\.gh$/i.test(value.trim());
}

// Keep in step with Auth::MIN_PASSWORD_LENGTH in admin_backend/services/adminservice.php.
const MIN_PASSPHRASE_LENGTH = 12;

function getErrorMessage(error) {
  if (error instanceof Error && error.message) {
    return error.message;
  }

  return "The request could not be completed. Please try again.";
}

// onAuthenticated(admin) is called after a successful verification, so the
// main app can route to the dashboard once that route exists.
// notice: an optional message to show on load (e.g. "Your session has expired").
function AdminSignIn({ onAuthenticated, notice = "" }) {
  // Form values and authentication stage are managed locally.
  // mode is "signin" for returning admins and "signup" for first-time admins.
  const [mode, setMode] = useState("signin");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  // First-time sign-up needs the one-time invite code from the system owner.
  const [inviteCode, setInviteCode] = useState("");
  const [showPassword, setShowPassword] = useState(false);

  // Request and feedback states.
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState(notice);
  const [successMessage, setSuccessMessage] = useState("");

  // "checking" while asking the server on load, then "signedIn" or "signedOut".
  const [sessionStatus, setSessionStatus] = useState("checking");
  const [signedInAdmin, setSignedInAdmin] = useState(null);

  // On load: if this browser already has a valid admin session, skip the form.
  useEffect(() => {
    let cancelled = false;

    getAdminSession()
      .then((session) => {
        if (cancelled) return;
        if (session.authenticated) {
          setSignedInAdmin(session.admin);
          setSessionStatus("signedIn");
          onAuthenticated?.(session.admin);
        } else {
          setSessionStatus("signedOut");
          if (session.message) setErrorMessage(session.message);
        }
      })
      .catch(() => {
        // If the check fails, just show the sign-in form.
        if (!cancelled) setSessionStatus("signedOut");
      });

    return () => {
      cancelled = true;
    };
    // Run once on load only.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function clearMessages() {
    setErrorMessage("");
    setSuccessMessage("");
  }

  const isSignup = mode === "signup";

  async function handleSignOut() {
    clearMessages();
    setIsSubmitting(true);
    try {
      await logoutAdmin();
    } catch {
      // Even if the request fails, return to the form; the server session
      // expires on its own.
    }
    setSignedInAdmin(null);
    setSessionStatus("signedOut");
    setMode("signin");
    setSuccessMessage("You have been signed out.");
    setIsSubmitting(false);
  }

  // Switch between "Sign in" and "Create account".
  function switchMode(nextMode) {
    clearMessages();
    setMode(nextMode);
    setPassword("");
    setConfirmPassword("");
    setInviteCode("");
    setShowPassword(false);
  }

  // Submit the email and password (sign in, or first-time sign-up for allowlisted emails).
  async function handleLogin(event) {
    event.preventDefault();
    clearMessages();

    const normalizedEmail = email.trim();

    if (!isInstitutionalEmail(normalizedEmail)) {
      setErrorMessage(
        "Enter an approved institutional email address ending in @wiuc-ghana.edu.gh."
      );
      return;
    }

    if (!password) {
      setErrorMessage("Enter your administrative passphrase.");
      return;
    }

    if (isSignup) {
      if (!inviteCode.trim()) {
        setErrorMessage("Enter the invite code you were given.");
        return;
      }

      if (password.length < MIN_PASSPHRASE_LENGTH) {
        setErrorMessage(
          `Your passphrase must be at least ${MIN_PASSPHRASE_LENGTH} characters long.`
        );
        return;
      }

      if (password !== confirmPassword) {
        setErrorMessage("The two passphrases do not match.");
        return;
      }
    }

    setIsSubmitting(true);

    try {
      const credentials = { email: normalizedEmail, password };
      const result = isSignup
        ? await signupAdmin({ ...credentials, inviteCode: inviteCode.trim() })
        : await authenticateAdmin(credentials);

      if (result?.authenticated !== true) {
        throw new Error("The server did not confirm administrator authentication.");
      }

      setPassword("");
      setConfirmPassword("");
      setInviteCode("");
      setShowPassword(false);
      setSuccessMessage(
        result.message || "Administrator authentication was successful."
      );

      // The PHP backend has started the admin session (cookie) in this request.
      // Navigation to the dashboard is left to the parent app.
      setSignedInAdmin(result.admin);
      setSessionStatus("signedIn");
      onAuthenticated?.(result.admin);
    } catch (error) {
      setErrorMessage(getErrorMessage(error));
    } finally {
      setIsSubmitting(false);
    }
  }

  return (
    <main className="ar-admin-signin">
      <section className="ar-admin-card" aria-label="Administrative sign in">
        <aside className="ar-admin-brand-panel">
          <div className="ar-admin-brand-content">
            <div className="ar-admin-brand-row">
              <div className="ar-admin-crest" aria-hidden="true">
                <InstitutionIcon />
              </div>
              <div className="ar-admin-brand-identity">
                <span className="ar-admin-brand-kicker">RESOURCE FINDER</span>
                <span className="ar-admin-brand-name">Admin Portal</span>
              </div>
            </div>

            <div className="ar-admin-brand-message">
              <h1>Resource Governance</h1>
              <p>
                Administrative orchestration console for Admins,
                streamlining hall allocations, course representative
                access management, and timetable governance across WIUC Accra
                campuses.
              </p>
            </div>
          </div>
        </aside>

        <section className="ar-admin-form-panel">
          <div className="ar-admin-form-inner">
            <header className="ar-admin-form-heading">
              <h2>
                {sessionStatus === "signedIn"
                  ? "You're Signed In"
                  : isSignup
                    ? "Create Administrator Account"
                    : "Administrative Sign In"}
              </h2>
              <p>
                {sessionStatus === "checking"
                  ? "Checking your session..."
                  : sessionStatus === "signedIn"
                    ? "Your administrator session is active."
                    : isSignup
                      ? "First-time setup for invited administrators. You need the invite code the system owner gave you."
                      : "Access is strictly restricted to authorized system administrators."}
              </p>
            </header>

            {sessionStatus === "signedIn" && (
              <div className="ar-admin-form">
                <div className="ar-admin-session-panel">
                  <p className="ar-admin-session-label">Signed in as</p>
                  <p className="ar-admin-session-email">{signedInAdmin?.email}</p>
                </div>

                {successMessage && (
                  <p className="ar-admin-success" role="status">
                    {successMessage}
                  </p>
                )}

                <button
                  className="ar-admin-submit-button"
                  type="button"
                  onClick={handleSignOut}
                  disabled={isSubmitting}
                >
                  <span>{isSubmitting ? "Signing out..." : "Sign Out"}</span>
                </button>
              </div>
            )}

            {sessionStatus === "signedOut" && (
              <form className="ar-admin-form" onSubmit={handleLogin} noValidate>
                <div className="ar-admin-field">
                  <label htmlFor="admin-email">Institutional Staff Email</label>
                  <div className="ar-admin-input-wrap">
                    <span className="ar-admin-input-icon">
                      <IdIcon />
                    </span>
                    <input
                      id="admin-email"
                      name="email"
                      type="email"
                      autoComplete="username"
                      placeholder="admin.reg@wiuc-ghana.edu.gh"
                      value={email}
                      onChange={(event) => {
                        setEmail(event.target.value);
                        clearMessages();
                      }}
                      required
                      maxLength={254}
                      aria-describedby="admin-email-help"
                    />
                  </div>
                  <p className="ar-admin-field-help" id="admin-email-help">
                    Use an approved email address.
                  </p>
                </div>

                {isSignup && (
                  <div className="ar-admin-field">
                    <label htmlFor="admin-invite">Invite Code</label>
                    <div className="ar-admin-input-wrap">
                      <span className="ar-admin-input-icon">
                        <KeyIcon />
                      </span>
                      <input
                        id="admin-invite"
                        name="inviteCode"
                        type="text"
                        autoComplete="one-time-code"
                        autoCapitalize="characters"
                        spellCheck={false}
                        placeholder="XXXX-XXXX-XXXX"
                        value={inviteCode}
                        onChange={(event) => {
                          setInviteCode(event.target.value);
                          clearMessages();
                        }}
                        required
                        maxLength={64}
                        aria-describedby="admin-invite-help"
                      />
                    </div>
                    <p className="ar-admin-field-help" id="admin-invite-help">
                      From the system owner. It works once and expires after 48 hours.
                    </p>
                  </div>
                )}

                <div className="ar-admin-field">
                  <label htmlFor="admin-password">
                    {isSignup ? "Create Passphrase" : "Administrative Passphrase"}
                  </label>
                  <div className="ar-admin-input-wrap">
                    <span className="ar-admin-input-icon">
                      <KeyIcon />
                    </span>
                    <input id="admin-password" name="password" type={showPassword ? "text" : "password"} autoComplete={isSignup ? "new-password" : "current-password"} placeholder={isSignup ? `At least ${MIN_PASSPHRASE_LENGTH} characters` : "Enter passphrase"} value={password}
                      onChange={(event) => {
                        setPassword(event.target.value);
                        clearMessages();
                      }}
                      required
                      maxLength={1024}
                    />
                    <button
                      className="ar-admin-password-toggle"
                      type="button"
                      onClick={() => setShowPassword((visible) => !visible)}
                      aria-label={showPassword ? "Hide passphrase" : "Show passphrase"}
                      aria-pressed={showPassword}
                    >
                      <EyeIcon hidden={showPassword} />
                    </button>
                  </div>
                </div>

                {isSignup && (
                  <div className="ar-admin-field">
                    <label htmlFor="admin-password-confirm">Confirm Passphrase</label>
                    <div className="ar-admin-input-wrap">
                      <span className="ar-admin-input-icon">
                        <KeyIcon />
                      </span>
                      <input
                        id="admin-password-confirm"
                        name="confirmPassword"
                        type={showPassword ? "text" : "password"}
                        autoComplete="new-password"
                        placeholder="Re-enter passphrase"
                        value={confirmPassword}
                        onChange={(event) => {
                          setConfirmPassword(event.target.value);
                          clearMessages();
                        }}
                        required
                        maxLength={1024}
                      />
                    </div>
                  </div>
                )}

                {errorMessage && (
                  <p className="ar-admin-error" role="alert">
                    {errorMessage}
                  </p>
                )}

                {successMessage && (
                  <p className="ar-admin-success" role="status">
                    {successMessage}
                  </p>
                )}

                <button
                  className="ar-admin-submit-button"
                  type="submit"
                  disabled={isSubmitting}
                >
                  <span>
                    {isSubmitting
                      ? isSignup
                        ? "Creating account..."
                        : "Signing in..."
                      : isSignup
                        ? "Create Account"
                        : "Sign In"}
                  </span>
                  {!isSubmitting && <ArrowIcon />}
                </button>

                <p className="ar-admin-mode-switch">
                  {isSignup ? "Already have an account?" : "New administrator?"}{" "}
                  <button
                    type="button"
                    className="ar-admin-link-button"
                    onClick={() => switchMode(isSignup ? "signin" : "signup")}
                    disabled={isSubmitting}
                  >
                    {isSignup ? "Sign in" : "Create your account"}
                  </button>
                </p>
              </form>
            )}
          </div>
        </section>
      </section>
    </main>
  );
}

export default AdminSignIn;
