/* import React from "react"; */
import { BrowserRouter,/*  Navigate, */ Route, Routes } from "react-router-dom";
import Dashboard from "./Dashboard";
import BrowseHalls from "./BrowseHalls";
import NavBar from "../components/navbar";


function AppRoutes() {
  return (
    <Routes>
        <Route path="/public/pages.html" element={<Dashboard />}/>
        <Route path="/dashboard" element={<Dashboard />} />
        <Route path="/browse-halls" element={<BrowseHalls/>}/>
    </Routes>
  );
}

export default function App() {
  return (
    <BrowserRouter>
      <NavBar />
      <AppRoutes />
    </BrowserRouter>
  );
}
