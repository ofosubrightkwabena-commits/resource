import { useState } from "react";
import AdminSignIn from "./AdminSignIn";
import AdminDashboard from "./AdminDashboard";

// Top-level admin portal: shows the sign-in page until a session exists,
// then the dashboard. Returning to sign-in (sign out or expired session)
// can carry a notice to show on the form.
function AdminApp() {
  const [admin, setAdmin] = useState(null);
  const [notice, setNotice] = useState("");

  if (!admin) {
    return (
      <AdminSignIn
        notice={notice}
        onAuthenticated={(signedIn) => {
          setNotice("");
          setAdmin(signedIn);
        }}
      />
    );
  }

  return (
    <AdminDashboard
      admin={admin}
      onSignedOut={(message = "") => {
        setNotice(message);
        setAdmin(null);
      }}
    />
  );
}

export default AdminApp;
