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
    const load = async (file, target) => {
        const generation = (generations.get(target) || 0) + 1;
        generations.set(target, generation);
        if (!file || file.size > maxBytes) {
            status.textContent = 'Select one JSON configuration capture no larger than 2 MB.';
            return;
        }
        try {
            const text = await file.text();
            JSON.parse(text); // PHP remains authoritative.
            if (generations.get(target) !== generation) return;
            target.value = text;
            status.textContent = 'Configuration capture loaded. Select Validate or Reconcile.';
        } catch (_err) {
            if (generations.get(target) === generation) status.textContent = 'Invalid JSON. Configuration capture not loaded.';
        }
    };
    root.querySelectorAll('input[type=file][data-target]').forEach(input => {
        input.addEventListener('change', () => load(input.files[0], byId(input.dataset.target)));
    });
    root.querySelectorAll('.orchestrator-drop').forEach(target => {
        target.addEventListener('input', () => generations.set(target, (generations.get(target) || 0) + 1));
        target.addEventListener('dragover', event => event.preventDefault());
        target.addEventListener('drop', event => {
            event.preventDefault();
            if (event.dataTransfer.files.length !== 1) {
                status.textContent = 'Drop one configuration capture file at a time.';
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
