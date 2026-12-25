import { sendRequest } from "./apiClient";

/**
 * FIRST-TIME SIGN-UP:
 * Needs an email on the approved administrator list and the one-time invite
 * code the system owner generated for it (backend/admin_backend/bin/admins.php).
 * On success the backend creates the account and starts the session.
 */
export async function signupAdmin({ email, password, inviteCode }) {
  if (!email || !password || !inviteCode) {
    throw new Error("Email, invite code and password are required.");
  }

  const data = await sendRequest("admin.signup", {
    email: email.trim(),
    password,
    invite_code: inviteCode.trim(),
  });

  return {
    success: true,
    authenticated: data.authenticated === true,
    message: data.message || "Your administrator account has been created.",
    admin: data.admin || null,
  };
}

/**
 * SIGN-IN:
 * Sends the admin's email and password. On success the backend starts the session.
 */
export async function authenticateAdmin({ email, password }) {
  if (!email || !password) {
    throw new Error("Email and password are required.");
  }

  const data = await sendRequest("admin.login", { email: email.trim(), password });

  return {
    success: true,
    authenticated: data.authenticated === true,
    message: data.message || "Administrator authentication was successful.",
    admin: data.admin || null,
  };
}

/**
 * Asks whether this browser already has a signed-in admin session.
 */
export async function getAdminSession() {
  const data = await sendRequest("admin.session");
  return {
    authenticated: data.authenticated === true,
    admin: data.admin || null,
    message: data.message || "",
  };
}

/**
 * Ends the admin session on the server.
 */
export async function logoutAdmin() {
  return sendRequest("admin.logout");
}
