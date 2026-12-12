import { useState } from "react";
import {authenticateAdmin,verifyAdminOTP,resendAdminOTP,} from "../services/adminAuth";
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

function ResendIcon() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M20 7v5h-5M4 17v-5h5" />
      <path d="M5.5 9a7 7 0 0 1 11.8-2L20 12M4 12l2.7 5a7 7 0 0 0 11.8-2" />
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

function getErrorMessage(error) {
  if (error instanceof Error && error.message) {
    return error.message;
  }

  return "The request could not be completed. Please try again.";
}

function AdminSignIn() {
  // Form values and authentication stage are managed locally.
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [otp, setOtp] = useState("");
  const [challengeToken, setChallengeToken] = useState("");
  const [isOTPStage, setIsOTPStage] = useState(false);
  const [showPassword, setShowPassword] = useState(false);

  // Request and feedback states.
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [isResending, setIsResending] = useState(false);
  const [errorMessage, setErrorMessage] = useState("");
  const [successMessage, setSuccessMessage] = useState("");

  function clearMessages() {
    setErrorMessage("");
    setSuccessMessage("");
  }

  // Stage 1: submit the email and password to request an OTP.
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

    setIsSubmitting(true);

    try {
      const result = await authenticateAdmin({
        email: normalizedEmail,
        password,
      });

      if (!result?.challengeToken) {
        throw new Error(
          "The server did not provide a login verification reference. Please try again."
        );
      }

      setChallengeToken(result.challengeToken);
      setOtp("");
      setIsOTPStage(true);
      setSuccessMessage(
        result.message || "A verification code has been sent to your registered email."
      );
    } catch (error) {
      setErrorMessage(getErrorMessage(error));
    } finally {
      setIsSubmitting(false);
    }
  }

  // Stage 2: submit only the OTP and its pending-login challenge token.
  async function handleOTPVerification(event) {
    event.preventDefault();
    clearMessages();

    if (!/^\d{6}$/.test(otp)) {
      setErrorMessage("Enter the complete six-digit verification code.");
      return;
    }

    if (!challengeToken) {
      setErrorMessage(
        "Your login verification attempt is no longer available. Please sign in again."
      );
      return;
    }

    setIsSubmitting(true);

    try {
      const result = await verifyAdminOTP({
        otp,
        challengeToken,
      });

      if (result?.authenticated === true) {
        setSuccessMessage(
          result.message || "Administrator authentication was successful."
        );

        // Navigation will be added after the actual dashboard route is confirmed.
        // The PHP backend must establish the authenticated session in this request.
      } else {
        setErrorMessage(
          result?.message || "The server did not confirm administrator authentication."
        );
      }
    } catch (error) {
      setErrorMessage(getErrorMessage(error));
    } finally {
      setIsSubmitting(false);
    }
  }

  // Resend uses the pending-login reference, not the email or password.
  async function handleResendCode() {
    clearMessages();

    if (!challengeToken) {
      setErrorMessage(
        "Your login verification attempt is no longer available. Please sign in again."
      );
      return;
    }

    setIsResending(true);

    try {
      const result = await resendAdminOTP({ challengeToken });

      if (result?.success === true) {
        setOtp("");
        setSuccessMessage(
          result.message || "A new verification code has been sent."
        );
      } else {
        setErrorMessage(
          result?.message || "The server could not resend the verification code."
        );
      }
    } catch (error) {
      setErrorMessage(getErrorMessage(error));
    } finally {
      setIsResending(false);
    }
  }

  // Return to the credentials stage if the pending challenge expires or is invalid.
  function handleBackToLogin() {
    clearMessages();
    setIsOTPStage(false);
    setChallengeToken("");
    setOtp("");
    setPassword("");
    setShowPassword(false);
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
                {isOTPStage ? "Verify Your Identity" : "Administrative Sign In"}
              </h2>
              <p>
                {isOTPStage
                  ? "Enter the six-digit verification code sent to your registered institutional email."
                  : "Access is strictly restricted to authorized system administrators."}
              </p>
            </header>

            {!isOTPStage ? (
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

                <div className="ar-admin-field">
                  <label htmlFor="admin-password">Administrative Passphrase</label>
                  <div className="ar-admin-input-wrap">
                    <span className="ar-admin-input-icon">
                      <KeyIcon />
                    </span>
                    <input id="admin-password" name="password" type={showPassword ? "text" : "password"} autoComplete="current-password" placeholder="Enter passphrase" value={password}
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
                  disabled={isSubmitting || isResending}
                >
                  <span>
                    {isSubmitting ? "Checking credentials..." : "Continue"}
                  </span>
                  {!isSubmitting && <ArrowIcon />}
                </button>
              </form>
            ) : (
              <form
                className="ar-admin-form"
                onSubmit={handleOTPVerification}
                noValidate
              >
                <div className="ar-admin-otp-panel">
                  <p className="ar-admin-otp-title">Secondary Factor Verification</p>
                  <p className="ar-admin-otp-description">
                    A verification code has been requested for the institutional
                    email address you entered. The code is separate from your
                    password.
                  </p>

                  <div className="ar-admin-field">
                    <label className="ar-admin-visually-hidden" htmlFor="admin-otp">
                      Six-digit verification code
                    </label>
                    <input
                      className="ar-admin-otp-input"
                      id="admin-otp"
                      name="otp"
                      type="text"
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      pattern="[0-9]{6}"
                      placeholder="Enter 6-digit OTP"
                      value={otp}
                      onChange={(event) => {
                        const digitsOnly = event.target.value
                          .replace(/\D/g, "")
                          .slice(0, 6);
                        setOtp(digitsOnly);
                        clearMessages();
                      }}
                      maxLength={6}
                      required
                      autoFocus
                    />
                  </div>

                  <div className="ar-admin-otp-actions">
                    <button
                      type="button"
                      className="ar-admin-resend-button"
                      onClick={handleResendCode}
                      disabled={isResending || isSubmitting}
                    >
                      <ResendIcon />
                      {isResending ? "Sending..." : "Resend Code"}
                    </button>
                    <button
                      type="button"
                      className="ar-admin-back-button"
                      onClick={handleBackToLogin}
                      disabled={isResending || isSubmitting}
                    >
                      Back to sign in
                    </button>
                  </div>
                </div>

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
                  disabled={isSubmitting || isResending}
                >
                  <span>
                    {isSubmitting ? "Verifying code..." : "Verify & Authenticate"}
                  </span>
                  {!isSubmitting && <ArrowIcon />}
                </button>
              </form>
            )}
          </div>
        </section>
      </section>
    </main>
  );
}

export default AdminSignIn;
