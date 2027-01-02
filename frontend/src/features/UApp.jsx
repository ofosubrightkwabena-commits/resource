import { useEffect, useState } from 'react';
import '/src/styles/UApp.css';
import Notification from "../components/notification.jsx";
import { apiRequest } from "../services/api.js";

// Only follow redirects to pages on this site.
function safeRedirect(path, fallback = '/dashboard'){
    return typeof path === 'string' && path.startsWith('/') && !path.startsWith('//') ? path : fallback;
}

function UApp(){
    // id changes on every error, so the alert shows again even for the same message.
    const [alert,setAlert] = useState({ text: '', id: 0 });
    const [submitting,setSubmitting] = useState(false);

    // A rep who is still signed in skips the form.
    useEffect(()=>{
        let cancelled = false;
        apiRequest('me')
            .then(({ rep }) => {
                if(!cancelled){
                    window.location.replace(rep.needs_timetable ? '/public/onboard.html' : '/dashboard');
                }
            })
            .catch(() => { /* not signed in: stay on this page */ });
        return () => { cancelled = true; };
    },[]);

    function showError(text){
        setAlert(previous => ({ text, id: previous.id + 1 }));
    }

    async function handleSubmit(event){
        event.preventDefault();
        if(submitting) return;

        const formData = new FormData(event.currentTarget);
        const email = String(formData.get('email') ?? '').trim();
        const password = String(formData.get('passcode') ?? '');

        setSubmitting(true);
        try{
            const data = await apiRequest('login', { method: 'POST', body: { email, password } });
            // Leave the button disabled while the browser loads the next page.
            window.location.assign(safeRedirect(data.redirect));
        }catch(error){
            showError(error.message);
            setSubmitting(false);
        }
    }

    return(
        <>
        <div id="container">
            <div id="info_div">
                <p id="description">
                WIUC - Resource Finder is a web app that shows vacant
                lecture halls during certain periods and allows course representatives to book any of these halls for lectures.
                </p>
            </div>
            <div id="sign">
                <h2>Sign In</h2>
                    <form onSubmit={handleSubmit} aria-busy={submitting}>
                        <div><input type="email" name="email" id="email" required placeholder='E-mail' aria-label='E-mail' autoComplete='username' disabled={submitting} /><span><svg xmlns="http://www.w3.org/2000/svg" width={24} height={24} viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" strokeWidth={1.5}><circle cx={12} cy={6} r={4}></circle><path strokeLinecap="round" d="M19.998 18q.002-.246.002-.5c0-2.485-3.582-4.5-8-4.5s-8 2.015-8 4.5S4 22 12 22c2.231 0 3.84-.157 5-.437"></path></g></svg></span></div>
                        <div><input type="password" name='passcode' id='passcode' placeholder='Password' aria-label='Password' autoComplete='current-password' required disabled={submitting} /><span><svg xmlns="http://www.w3.org/2000/svg" width={24} height={24} viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="m10 17l-4-4l1.41-1.41L10 14.17l6.59-6.59L18 9m-6-8L3 5v6c0 5.55 3.84 10.74 9 12c5.16-1.26 9-6.45 9-12V5z"></path></svg></span></div>
                        <button type="submit" disabled={submitting}>{submitting ? 'signing in…' : 'sign in'}</button>
                    </form>
            </div>
        </div>
        <Notification key={alert.id} message={alert.text} />
        </>
    )
}

export default UApp
