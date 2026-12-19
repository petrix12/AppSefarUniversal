try { localStorage.setItem('sefar.registration-email-confirmed', String(Date.now())); } catch (_) { /* Polling also supports browsers with restricted storage. */ }
