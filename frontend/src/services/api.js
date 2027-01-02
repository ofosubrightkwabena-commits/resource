export class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.name = "ApiError";
    this.status = status;
  }
}


export async function apiRequest(path, { method = "GET", body } = {}) {
  const headers = { Accept: "application/json" };
  if (body !== undefined) {
    headers["Content-Type"] = "application/json";
  }
  return send(path, {
    method,
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

// Sends a file as multipart form data; the browser sets the Content-Type with its boundary.
export async function apiUpload(path, field, file) {
  const form = new FormData();
  form.append(field, file);
  return send(path, { method: "POST", headers: { Accept: "application/json" }, body: form });
}

async function send(path, { method, headers, body }) {
  let response;
  try {
    response = await fetch(`/api/${path}`, {
      method,
      credentials: "same-origin",
      headers,
      body,
    });
  } catch {
    throw new ApiError("Can't reach the server. Check your connection and try again.", 0);
  }

  let data = null;
  try {
    data = await response.json();
  } catch {
    // Not JSON: usually the backend isn't running or isn't set up.
  }

  if (response.status === 413 && data === null) {
    // Refused by the web server before PHP saw it.
    throw new ApiError("The file is too large to upload.", 413);
  }
  if (response.status === 403 && data?.redirect === "/public/onboard.html") {
    // The rep has no timetable for this semester (e.g. a new one just started).
    window.location.replace(data.redirect);
  }
  if (!response.ok || data === null || data.success === false) {
    const message =
      data?.error ??
      (data === null
        ? "The server isn't responding correctly. Please try again later."
        : "Something went wrong, please try again.");
    throw new ApiError(message, response.status);
  }

  return data;
}
