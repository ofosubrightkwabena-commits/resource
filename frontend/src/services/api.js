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

  let response;
  try {
    response = await fetch(`/api/${path}`, {
      method,
      credentials: "same-origin",
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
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
