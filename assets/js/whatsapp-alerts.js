'use strict';

(() => {
    const button = document.getElementById('wa-notifications');
    const badge = document.getElementById('wa-unread');
    const notice = document.getElementById('wa-notice');
    if (!button || !badge || !notice) return;
    const key = 'sendmails.whatsapp.alert.' + button.dataset.user;
    let latest;
    let audio;
    let enabled = false;
    let polling = false;
    let hideNotice;

    button.addEventListener('click', async () => {
        const permission = 'Notification' in window ? Notification.requestPermission().catch(() => 'denied') : null;
        const Audio = window.AudioContext || window.webkitAudioContext;
        if (Audio) {
            try {
                audio = audio || new Audio();
                await audio.resume();
            } catch {
                audio = null;
            }
        }
        enabled = true;
        button.setAttribute('aria-pressed', 'true');
        const status = await permission;
        showNotice(status === 'granted'
            ? 'Sonido y notificaciones de escritorio activados.'
            : 'Sonido activado. Permití las notificaciones de este sitio en el navegador para ver avisos en Windows.');
    });

    function showNotice(message) {
        notice.textContent = message;
        notice.hidden = false;
        clearTimeout(hideNotice);
        hideNotice = setTimeout(() => { notice.hidden = true; }, 7000);
    }

    function desktopAlert(id) {
        try {
            if (BigInt(localStorage.getItem(key) || '0') >= id) return;
            localStorage.setItem(key, String(id));
        } catch {
            // Alertas disponibles aunque el navegador bloquee el almacenamiento.
        }
        if (audio?.state === 'running') {
            const tone = audio.createOscillator();
            const volume = audio.createGain();
            volume.gain.value = 0.12;
            tone.frequency.value = 740;
            tone.connect(volume).connect(audio.destination);
            tone.start();
            tone.stop(audio.currentTime + 0.22);
        }
        if ('Notification' in window && Notification.permission === 'granted') {
            try {
                const notification = new Notification('Nuevo mensaje de WhatsApp', {
                    body: 'Abrí la bandeja de SendMails para atenderlo.',
                    icon: 'favicon.png', tag: 'sendmails-whatsapp'
                });
                notification.onclick = () => {
                    window.focus();
                    window.location.href = 'whatsapp_inbox.php';
                    notification.close();
                };
            } catch {
                // El aviso en la página sigue disponible.
            }
        }
    }

    async function refresh() {
        if (polling) return;
        polling = true;
        try {
            const response = await fetch('whatsapp_inbox_api.php', {cache: 'no-store'});
            if (!response.ok || response.redirected) return;
            const data = await response.json();
            const current = BigInt(data.latest);
            const unread = Number(data.unread);
            badge.textContent = unread > 99 ? '99+' : unread;
            badge.setAttribute('aria-label', unread + ' mensajes sin leer');
            badge.title = unread + ' mensajes sin leer';
            badge.hidden = unread === 0;
            button.textContent = (enabled ? 'Alertas activas' : 'Alertas WhatsApp') + (unread ? ' (' + unread + ')' : '');
            if (latest !== undefined && current > latest) {
                showNotice('Llegaron mensajes nuevos de WhatsApp.');
                desktopAlert(current);
            }
            latest = current;
        } catch {
            // El siguiente ciclo vuelve a consultar.
        } finally {
            polling = false;
        }
    }

    refresh();
    setInterval(refresh, 8000);
    window.addEventListener('focus', refresh);
    document.addEventListener('wa-inbox-updated', refresh);
})();
