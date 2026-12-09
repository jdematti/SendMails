(() => {
    'use strict';
    const element = (tag, text, className) => {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    };
    function formatted(node, text) {
        const pattern = /(```[\s\S]+?```|`[^`\n]+`|\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~)/g;
        let position = 0;
        for (const match of String(text || '').matchAll(pattern)) {
            node.append(text.slice(position, match.index));
            const token = match[0], size = token.startsWith('```') ? 3 : 1;
            const tag = token[0] === '*' ? 'strong' : token[0] === '_' ? 'em' : token[0] === '~' ? 's' : 'code';
            node.append(element(tag, token.slice(size, -size)));
            position = match.index + token.length;
        }
        node.append(String(text || '').slice(position));
    }
    window.renderWhatsAppPreview = (container, data) => {
        container.replaceChildren(); container.hidden = !data;
        if (!data) return;
        const panel = element('section', undefined, 'wa-campaign-preview');
        panel.setAttribute('aria-label', 'Vista previa de WhatsApp');
        const title = element('div', undefined, 'wa-preview-heading');
        title.append(element('strong', 'Tu plantilla'), element('small', data.name));
        const canvas = element('div', undefined, 'wa-preview-canvas');
        const bubble = element('div', undefined, 'wa-preview-bubble');
        if (data.image_url) {
            const url = new URL(data.image_url,location.href);
            const localMedia=url.origin===location.origin && url.pathname.endsWith('/campaign_media.php');
            if ((url.protocol === 'https:' || localMedia) && !url.username && !url.password) {
                const image = element('img', undefined, 'wa-preview-image');
                image.alt = 'Imagen de la campaña'; image.referrerPolicy = 'no-referrer';
                image.addEventListener('error', () => {
                    image.hidden = true;
                    bubble.prepend(element('p', 'No se pudo cargar la imagen. Revisá que la URL sea pública y abra una imagen directamente.', 'wa-preview-image-error'));
                }, {once:true});
                image.src = url.href; bubble.append(image);
            }
        }
        if (data.header) bubble.append(element('strong', data.header, 'wa-preview-text-header'));
        const body = element('div', undefined, 'wa-preview-body');
        formatted(body, data.body ?? (data.components || []).find(c => c.type === 'BODY')?.text ?? '');
        bubble.append(body);
        if (data.footer) bubble.append(element('div', data.footer, 'wa-preview-footer'));
        bubble.append(element('span', data.time || '', 'wa-preview-time'));
        for (const button of data.buttons || []) {
            bubble.append(element('div', button.text || 'Botón', 'wa-preview-button'));
        }
        canvas.append(bubble); panel.append(title, canvas);
        const example = [data.example_name, data.example_phone].filter(Boolean).join(' · ');
        panel.append(element('p', example ? 'Ejemplo: ' + example : 'Vista previa orientativa del mensaje.', 'wa-preview-example'));
        container.append(panel);
    };
})();
