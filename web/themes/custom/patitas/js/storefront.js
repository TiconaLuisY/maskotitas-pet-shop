(function (Drupal, drupalSettings, once) {
  'use strict';
  Drupal.behaviors.patitas = {
    attach(context) {
      once('patitas-menu', '.menu-toggle', context).forEach(button => {
        button.addEventListener('click', () => {
          const expanded = button.getAttribute('aria-expanded') === 'true';
          button.setAttribute('aria-expanded', String(!expanded));
          document.getElementById('main-nav').classList.toggle('is-open', !expanded);
        });
      });
      once('patitas-chat', '#patitas-chat', context).forEach(panel => {
        const launcher = document.querySelector('.chat-launcher');
        const close = panel.querySelector('.chat-close');
        const form = panel.querySelector('form');
        const input = form.querySelector('input');
        const sendButton = form.querySelector('button');
        const messages = panel.querySelector('.chat-messages');
        let busy = false;
        let token;
        function openChat(open) {
          panel.hidden = !open;
          launcher.setAttribute('aria-expanded', String(open));
          if (open) input.focus();
        }
        launcher.addEventListener('click', () => openChat(panel.hidden));
        close.addEventListener('click', () => { openChat(false); launcher.focus(); });
        panel.addEventListener('keydown', event => { if (event.key === 'Escape') { openChat(false); launcher.focus(); } });
        document.querySelectorAll('[data-open-chat]').forEach(button => button.addEventListener('click', () => openChat(true)));
        function append(text, kind, links = []) {
          const bubble = document.createElement('div');
          bubble.className = `chat-message chat-message--${kind}`;
          bubble.textContent = text;
          for (const item of links) {
            if (typeof item.url !== 'string' || !item.url.startsWith('/') || item.url.startsWith('//')) continue;
            const link = document.createElement('a');
            link.href = item.url;
            link.textContent = item.label;
            bubble.appendChild(link);
          }
          messages.appendChild(bubble);
          messages.scrollTop = messages.scrollHeight;
          return bubble;
        }
        async function send(message) {
          message = message.trim();
          if (busy || !message || message.length > 600) return;
          busy = true;
          input.value = '';
          sendButton.disabled = true;
          panel.querySelectorAll('[data-chat-prompt]').forEach(button => { button.disabled = true; });
          append(message, 'user');
          const pending = append('Buscando en el catálogo…', 'bot');
          const controller = new AbortController();
          const timeout = setTimeout(() => controller.abort(), 30000);
          try {
            const settings = drupalSettings.patitas;
            if (!token) {
              const response = await fetch(settings.tokenUrl, { credentials: 'same-origin', signal: controller.signal });
              if (!response.ok) throw new Error('No se pudo iniciar el chat. Inténtalo otra vez.');
              token = await response.text();
            }
            const response = await fetch(settings.chatUrl, {
              method: 'POST', credentials: 'same-origin', signal: controller.signal,
              headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
              body: JSON.stringify({ message })
            });
            if (response.status === 403) token = null;
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'No se pudo enviar el mensaje. Inténtalo otra vez.');
            pending.remove();
            append(data.reply, 'bot', data.links || []);
          } catch (error) {
            pending.remove();
            append(error.name === 'AbortError' ? 'La consulta tardó demasiado. Vuelve a intentarlo en un momento.' : error.message, 'error');
          } finally {
            clearTimeout(timeout);
            busy = false;
            sendButton.disabled = false;
            panel.querySelectorAll('[data-chat-prompt]').forEach(button => { button.disabled = false; });
            input.focus();
          }
        }
        form.addEventListener('submit', event => { event.preventDefault(); send(input.value); });
        panel.querySelectorAll('[data-chat-prompt]').forEach(button => button.addEventListener('click', () => send(button.dataset.chatPrompt)));
      });
    }
  };
})(Drupal, drupalSettings, once);
