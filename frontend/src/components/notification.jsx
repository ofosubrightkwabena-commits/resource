import { useState,useEffect } from 'react';
import '/src/components/notification.css';

// Shows `message` when mounted and hides it after 5 seconds.
// Give it a new `key` to show it again, even with the same text.
function Notification({message}){
    const [reveal,setReveal] = useState(Boolean(message));

    useEffect(() => {
        if (!message) {
            return;
        }

        const timer = setTimeout(() => {
            setReveal(false);
        }, 5000);

        
        return () => {
            clearTimeout(timer);
        };
    }, [message]);
    
    return(
       <>
            
                <div id="alert" className={reveal ? "show":""} role="alert">
                    <p className='svg'>
                        <svg xmlns="http://www.w3.org/2000/svg" width="1.5em" height="1.5em" viewBox="0 0 24 24">
                            <path fill="#ff2600da" d="M12.5 8.752a.5.5 0 0 0-1 0v6a.5.5 0 0 0 1 0Z"></path>
                            <circle cx={11.999} cy={16.736} r={0.5} fill="#ff2600da"></circle>
                            <path fill="#ff2600da" d="M18.642 20.934H5.385a2.5 2.5 0 0 1-2.222-3.644L9.792 4.421a2.5 2.5 0 0 1 4.444 0l6.629 12.869a2.5 2.5 0 0 1-2.223 3.644M12.014 4.065a1.48 1.48 0 0 0-1.334.814L4.052 17.748a1.5 1.5 0 0 0 1.333 2.186h13.257a1.5 1.5 0 0 0 1.334-2.186L13.348 4.879a1.48 1.48 0 0 0-1.334-.814"></path>
                        </svg>
                    </p>
                    <p className="notify">{message}</p>
                </div>
       </>
    )
}

export default Notification