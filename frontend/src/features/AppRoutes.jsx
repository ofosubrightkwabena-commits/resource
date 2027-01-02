import { useEffect, useState } from "react";
import { BrowserRouter, Navigate, Route, Routes } from "react-router-dom";
import Dashboard from "./Dashboard";
import BrowseHalls from "./BrowseHalls";
import Notifications from "./Notifications";
import MyBookings from "./MyBookings";
import PassItOn from "./PassItOn";
import NavBar from "../components/navbar";
import { apiRequest } from "../services/api";


function AppRoutes() {
  return (
    <Routes>
        <Route path="/public/pages.html" element={<Navigate to="/dashboard" replace />} />
        <Route path="/dashboard" element={<Dashboard />} />
        <Route path="/browse-halls" element={<BrowseHalls/>}/>
        <Route path="/bookings" element={<MyBookings />} />
        <Route path="/pass-it-on" element={<PassItOn />} />
        <Route path="/notifications" element={<Notifications />} />
        <Route path="*" element={<Navigate to="/dashboard" replace />} />
    </Routes>
  );
}

export default function App() {
  // The signed-in rep, loaded once for the whole app.
  const [rep, setRep] = useState(null);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiRequest("me")
      .then(({ rep }) => {
        if (cancelled) return;
        // The main pages are only for reps who have uploaded this semester's timetable.
        if (rep.needs_timetable) {
          window.location.replace("/public/onboard.html");
          return;
        }
        setRep(rep);
        setReady(true);
      })
      .catch((error) => {
        if (cancelled) return;
        if (error.status === 401) {
          window.location.replace("/public/userin.html");
          return;
        }
        // Backend trouble: still show the app; pages report their own errors.
        setReady(true);
      });
    return () => { cancelled = true; };
  }, []);

  if (!ready) {
    return null;
  }

  return (
    <BrowserRouter>
      <NavBar rep={rep} onRepChange={setRep} />
      <AppRoutes />
    </BrowserRouter>
  );
}
