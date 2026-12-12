
const API_URL = "fuck off";

async function sendRequest(action, payload = {}) {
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
    throw new Error(
      data.message || "The request could not be completed."
    );
  }

  return data;
}

/**
 * STEP 1:
 * Sends the admin's email and password.
 * The backend verifies the credentials and sends an OTP.
 */
export async function authenticateAdmin({ email, password }) {
  if (!email || !password) {
    throw new Error("Email and password are required.");
  }

  const data = await sendRequest("admin.login", {email: email.trim(),password,});

  if (!data.otp_required || !data.challenge_token) {
    throw new Error("The server did not initiate OTP verification.");
  }

  return {
    success: true,
    otpRequired: true,
    challengeToken: data.challenge_token,
    message: data.message || "A verification code has been sent to your email.",
    expiresIn: data.expires_in,
  };
}

/**
 * STEP 2:
 * Sends the OTP and temporary challenge reference.
 * The password is NOT sent again.
 */
export async function verifyAdminOTP({ otp, challengeToken }) {
  if (!/^\d{6}$/.test(otp || "")) {
    throw new Error("Enter a valid six-digit verification code.");
  }

  if (!challengeToken) {
    throw new Error("Your login verification session has expired. Please sign in again.");
  }

  const data = await sendRequest("admin.verify_otp", {
    otp,
    challenge_token: challengeToken,
  });

  return {
    success: true,
    authenticated: true,
    message: data.message || "Admin verification successful.",
    admin: data.admin || null,
  };
}

/**
 * Resends the OTP for the current login challenge.
 */
export async function resendAdminOTP({ challengeToken }) {
  if (!challengeToken) {
    throw new Error("Your login verification session has expired. Please sign in again.");
  }

  const data = await sendRequest("admin.resend_otp", {
    challenge_token: challengeToken,
  });

  return {
    success: true,
    message: data.message || "A new verification code has been sent.",
    expiresIn: data.expires_in,
  };
}
