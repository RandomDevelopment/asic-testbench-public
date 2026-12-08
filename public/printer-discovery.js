(() => {
    const discovery = document.querySelector('[data-printer-discovery]');
    if (!discovery) return;

    const form = discovery.closest('form');
    const choices = discovery.querySelector('select');
    const rescan = discovery.querySelector('button');
    const status = discovery.querySelector('[role="status"]');
    const savedPrinter = form.elements.namedItem('printer_id');
    const nameField = form.elements.namedItem('printer_name');
    const uriField = form.elements.namedItem('uri');
    const discoveredUri = form.elements.namedItem('discovered_uri');
    const discoveryProof = form.elements.namedItem('discovery_proof');
    const credential = form.elements.namedItem('credential_ref');
    const reviewed = form.elements.namedItem('printer_reviewed');
    let printers = [];
    const requiresIpv4 = discovery.hasAttribute('data-printer-bridge');

    function setPrinter(name, uri, proof = '') {
        nameField.value = name;
        uriField.value = uri;
        discoveredUri.value = uri;
        discoveryProof.value = proof;
        credential.value = '';
        reviewed.checked = false;
    }

    async function scan() {
        rescan.disabled = true;
        choices.disabled = true;
        choices.replaceChildren(new Option('Choose a printer', ''));
        printers = [];
        status.textContent = 'Scanning for printers…';

        try {
            const response = await fetch(discovery.dataset.printerDiscovery, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': form.elements.namedItem('_token').value,
                },
            });
            if (!response.ok) {
                throw new Error(response.status === 429 ? 'Too many scans. Try again in a minute.' : 'The appliance could not complete the request.');
            }
            const result = await response.json();
            printers = result.printers;
            printers.forEach(({ name, model, uri, proof }, index) => {
                const unavailable = requiresIpv4 && /^ipps?:\/\/\[/.test(uri);
                const option = new Option(`${name} · ${model || 'Model unavailable'} · ${uri}${unavailable ? ' · IPv4 required by the local bridge' : ''}`, index);
                option.disabled = unavailable;
                choices.add(option);
                if (!unavailable && uri === discoveredUri.value) {
                    choices.value = String(index);
                    discoveryProof.value = proof ?? '';
                }
            });
            if (result.error) {
                status.textContent = `${printers.length ? 'Scan incomplete' : 'Scan failed'}. ${result.error}`;
            } else {
                status.textContent = printers.length ? '' : 'No printers found.';
            }
        } catch (error) {
            status.textContent = `Scan failed. ${error.message}`;
        } finally {
            if (discoveredUri.value && choices.value === '') {
                const retained = { name: nameField.value, uri: discoveredUri.value, proof: discoveryProof.value };
                choices.add(new Option(`${retained.name} · ${retained.uri} · Selected earlier`, printers.length));
                choices.value = String(printers.length);
                printers.push(retained);
            }
            choices.disabled = choices.options.length === 1;
            rescan.disabled = false;
        }
    }

    uriField.addEventListener('input', () => {
        discoveredUri.value = '';
        discoveryProof.value = '';
        choices.value = '';
        reviewed.checked = false;
    });
    choices.addEventListener('change', () => {
        if (choices.value === '') {
            if (discoveredUri.value && uriField.value === discoveredUri.value) setPrinter('', '');
            return;
        }
        const { name, uri, proof } = printers[choices.value];
        if (savedPrinter) savedPrinter.value = '';
        setPrinter(name, uri, proof);
        document.querySelector('#manual-printer').open = true;
    });
    savedPrinter?.addEventListener('change', () => {
        if (!savedPrinter.value) return;
        choices.value = '';
        setPrinter('', '');
    });
    rescan.addEventListener('click', scan);
    discovery.hidden = false;
    scan();
})();
