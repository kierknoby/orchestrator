(() => {
    'use strict';
    const root = document.getElementById('orchestrator-workbench');
    if (!root) return;
    const maxBytes = 2 * 1024 * 1024;
    const byId = id => document.getElementById(id);
    const status = byId('orchestrator-file-status');
    const generations = new WeakMap();
    const profile = byId('orchestrator-profile');
    const localCaptureCommand = byId('orchestrator-local-capture-command');
    if (profile && localCaptureCommand) {
        profile.addEventListener('change', () => {
            localCaptureCommand.value = localCaptureCommand.dataset.commandPrefix + profile.value;
        });
    }
    const captureStatus = byId('orchestrator-capture-status');
    const compareButton = byId('orchestrator-compare');
    const referenceCapture = byId('orchestrator-reference');
    const targetCapture = byId('orchestrator-target');
    let updateCaptureStatus = () => {};
    if (captureStatus && referenceCapture && targetCapture && compareButton) {
        updateCaptureStatus = () => {
            let referenceLoaded = false;
            let targetLoaded = false;
            try { const parsed = JSON.parse(referenceCapture.value); referenceLoaded = Boolean(referenceCapture.value.trim()) && parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed); } catch (_err) {}
            try { const parsed = JSON.parse(targetCapture.value); targetLoaded = Boolean(targetCapture.value.trim()) && parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed); } catch (_err) {}
            if (referenceLoaded && targetLoaded) {
                captureStatus.className = 'alert alert-success orchestrator-capture-status';
                captureStatus.textContent = 'Both capture fields contain JSON. ';
                const link = document.createElement('a');
                link.href = '#orchestrator-compare';
                link.textContent = 'Continue to Compare';
                captureStatus.appendChild(link);
                captureStatus.appendChild(document.createTextNode('; full capture validation runs when submitted.'));
            } else {
                captureStatus.className = 'alert alert-info orchestrator-capture-status';
                captureStatus.textContent = !referenceLoaded && !targetLoaded
                    ? 'Import a reference capture and load or capture a target configuration to continue to Compare.'
                    : (!referenceLoaded ? 'Reference capture is missing or malformed. Import a valid capture to continue to Compare.' : 'Target capture is missing or malformed. Load or capture a valid target configuration to continue to Compare.');
            }
        };
        [referenceCapture,targetCapture].forEach(field => field.addEventListener('input',updateCaptureStatus));
        updateCaptureStatus();
    }
    const load = async (file, target) => {
        const generation = (generations.get(target) || 0) + 1;
        generations.set(target, generation);
        const kind = target?.dataset.kind || 'configuration capture';
        if (!file || file.size > maxBytes) {
            status.textContent = `Select one JSON ${kind} no larger than 2 MB.`;
            return;
        }
        try {
            const text = await file.text();
            JSON.parse(text); // PHP remains authoritative.
            if (generations.get(target) !== generation) return;
            target.value = text;
            status.textContent = `${kind[0].toUpperCase()}${kind.slice(1)} loaded. Continue with the appropriate workbench action.`;
            updateCaptureStatus();
        } catch (_err) {
            if (generations.get(target) === generation) status.textContent = `Invalid JSON. ${kind[0].toUpperCase()}${kind.slice(1)} not loaded.`;
        }
    };
    root.querySelectorAll('input[type=file][data-target]').forEach(input => {
        input.addEventListener('change', () => {
            const target = byId(input.dataset.target);
            if (input.dataset.kind && target) target.dataset.kind = input.dataset.kind;
            return load(input.files[0], target);
        });
    });
    root.querySelectorAll('input[type=file][data-target="orchestrator-media-reference"]').forEach(input => {
        input.addEventListener('change', () => {
            const target = byId(input.dataset.target);
            const file = input.files[0];
            if (!file || file.size > maxBytes) return;
            return file.text().then(text => {
                const envelope = JSON.parse(text);
                if (!envelope || typeof envelope !== 'object' || Array.isArray(envelope)
                    || !envelope.configuration_capture) return;
                const capture = byId('orchestrator-reference');
                if (capture && !capture.value.trim()) {
                    capture.value = JSON.stringify(envelope.configuration_capture,null,2);
                    const selectedProfile=byId('orchestrator-profile');
                    if (selectedProfile) selectedProfile.value='recordings';
                    updateCaptureStatus();
                }
            }).catch(() => {});
        });
    });
    root.querySelectorAll('.orchestrator-drop').forEach(target => {
        target.addEventListener('input', () => generations.set(target, (generations.get(target) || 0) + 1));
        target.addEventListener('dragover', event => event.preventDefault());
        target.addEventListener('drop', event => {
            event.preventDefault();
            if (event.dataTransfer.files.length !== 1) {
                status.textContent = 'Drop one JSON file at a time.';
                return;
            }
            return load(event.dataTransfer.files[0], target);
        });
    });
    const copy = async field => {
        const command = byId(field);
        try {
            await navigator.clipboard.writeText(command.value);
            byId('orchestrator-copy-status').textContent = 'Command copied.';
        } catch (_err) {
            command.focus(); command.select();
            byId('orchestrator-copy-status').textContent = 'Command selected. Copy it manually.';
        }
    };
    root.querySelectorAll('[data-copy]').forEach(button => {
        button.addEventListener('click', () => copy(button.dataset.copy));
    });
    const downloadText = (content, filename, type) => {
        const url = URL.createObjectURL(new Blob([content], {type}));
        const link = document.createElement('a');
        link.href = url; link.download = filename; link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    };
    root.querySelectorAll('[data-download-command]').forEach(button => {
        button.addEventListener('click', () => downloadText(byId(button.dataset.downloadCommand).value, button.dataset.filename, 'text/plain'));
    });
    const download = byId('orchestrator-download');
    if (download) {
        download.addEventListener('click', () => {
            const capture = byId('orchestrator-export').value;
            const meta = JSON.parse(capture);
            const source = meta.source.replace(/[^A-Za-z0-9.-]/g, '_');
            const profile = (meta.profile || 'capture').replace(/[^A-Za-z0-9.-]/g, '_');
            downloadText(capture, source + '-' + profile + '-orchestrator.json', 'application/json');
        });
    }
})();
