<?php
// Features that are built but not switched on yet. Shared by the rep app and the admin portal.

// Equipment requests (projectors, microphones, ...) on My Bookings. While false, reps
// can open the request form but nothing is sent, and the API refuses new requests.
// Set to true when the admin side for handling requests is ready.
const EQUIPMENT_REQUESTS_ENABLED = false;

const EQUIPMENT_NOT_AVAILABLE_MESSAGE =
    "Equipment requests are not available yet. This feature will be switched on in a future update, so your request has not been sent.";
