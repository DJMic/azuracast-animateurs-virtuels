export function createApi(base) {
    let csrf = "";

    async function request(path, {method = "GET", body = undefined} = {}) {
        const url = new URL(`${base}${path}`, window.location.origin);
        const headers = {"Accept": "application/json"};
        if (method !== "GET") {
            headers["Content-Type"] = "application/json";
            headers["X-CSRF-Token"] = csrf;
        }
        let response;
        try {
            response = await fetch(url, {
                method,
                headers,
                credentials: "same-origin",
                body: body === undefined ? undefined : JSON.stringify(body),
            });
        } catch {
            throw new Error("Le serveur AzuraCast ne répond pas. Vérifiez votre connexion.");
        }
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            if (response.status === 403) {
                throw new Error("Accès refusé : la permission « Gérer les médias » de la station est nécessaire.");
            }
            const error = new Error(data.message || `Erreur du serveur (HTTP ${response.status}).`);
            error.data = data;
            throw error;
        }
        if (data.csrf) csrf = data.csrf;
        return data;
    }

    const post = (path, body = {}) => request(path, {method: "POST", body});

    return {
        state: () => request("/state"),
        save: (settings) => post("/settings", settings),
        history: (page = 1, perPage = 25, filter = "all") => request(
            `/history?page=${page}&per_page=${perPage}&filter=${encodeURIComponent(filter)}`,
        ),
        clearHistory: () => post("/history/clear"),
        test: (hostId, promptId = "") => post("/test", {host_id: hostId, prompt_id: promptId}),
        broadcast: (jobId) => post(`/broadcast/${encodeURIComponent(jobId)}`),
        checkDeepSeek: (apiKey) => post("/check/deepseek", {api_key: apiKey}),
        checkBxInfo: (url, apiKey) => post("/check/bxinfo", {url, api_key: apiKey}),
        checkElevenLabs: (apiKey, voiceId, accountId = "") => post("/check/elevenlabs", {api_key: apiKey, voice_id: voiceId, account_id: accountId}),
        backupExport: () => request("/backup/export"),
        backupInfo: () => request("/backup/info"),
        backupPreview: (backup) => post("/backup/preview", {backup}),
        backupImport: (backup, selection) => post("/backup/import", {backup, selection}),
        backupUndo: () => post("/backup/undo"),
        tryPronunciation: (say, hostId) => post("/pronunciation/try", {say, host_id: hostId}),
        checkVoxtral: (apiKey) => post("/check/voxtral", {api_key: apiKey}),
        tryVoxtral: (voxtral, apiKey = "") => post("/voxtral/try", {voxtral, api_key: apiKey}),
        runChronicle: (id) => post(`/chronicles/${encodeURIComponent(id)}/run`),
        testSources: (chronicle) => post("/chronicles/sources", {chronicle}),
        geocode: (location) => post("/weather/geocode", {location}),
        mediaSearch: (q) => request(`/media/search?q=${encodeURIComponent(q)}`),
        credits: (refresh = false) => request(refresh ? "/credits?refresh=1" : "/credits"),
        preview: (payload) => post("/preview", payload),
        clipUrl: (jobId) => `${base}/clips/${encodeURIComponent(jobId)}`,
        library: () => request("/library"),
        libraryDelete: (hostId, id) => post(`/library/${encodeURIComponent(hostId)}/${encodeURIComponent(id)}/delete`),
        libraryDeleteObsolete: (hostId) => post(`/library/${encodeURIComponent(hostId)}/obsolete/delete`),
        libraryAudioUrl: (hostId, id) => `${base}/library/${encodeURIComponent(hostId)}/${encodeURIComponent(id)}/audio`,
    };
}
