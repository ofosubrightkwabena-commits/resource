// Shared request helper for the admin API. Every call is a POST with a JSON
// body containing an "action" name, sent with the session cookie.

// In development the Vite dev server forwards /admin-api/ to the admin backend
// (see vite.config.js), so requests are same-origin and the session cookie is
// sent automatically. VITE_ADMIN_API_URL can point somewhere else if needed.
const API_URL = import.meta.env.VITE_ADMIN_API_URL || "/admin-api/";

export async function sendRequest(action, payload = {}) {
  let response;

  try {
    response = await fetch(API_URL, {
      method: "POST",
      credentials: "include",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
      },
      body: JSON.stringify({
        action,
        ...payload,
      }),
    });
  } catch {
    throw new Error(
      "Unable to connect to the server. Check your connection and try again."
    );
  }

  let data;

  try {
    data = await response.json();
  } catch {
    throw new Error("The server returned an invalid response.");
  }

  if (!response.ok || data.success === false) {
    const error = new Error(
      data.message || "The request could not be completed."
    );
    // true when an admin-only action was refused because the session ended
    // (idle too long, past the maximum, or access removed): send the user to sign in.
    error.sessionExpired = data.session_expired === true;
    throw error;
  }

  return data;
}
