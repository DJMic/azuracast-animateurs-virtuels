<template>
    <div>
        <div
            v-if="dirty"
            class="alert alert-warning"
        >
            Des modifications ne sont pas encore enregistrées. Enregistrez-les d'abord : l'export ne contient que la
            configuration enregistrée, et un import repart de celle-ci.
        </div>

        <div class="row g-4">
            <!-- Export -->
            <div class="col-lg-5">
                <h3 class="fs-5">
                    Exporter
                </h3>
                <p class="small mb-2">
                    Télécharge un fichier de sauvegarde de cette station avec :
                </p>
                <ul class="small mb-2">
                    <li>les animateurs : voix et réglages, personnalité, prompts, tranches horaires, heures fixes et prompts imposés ;</li>
                    <li>les chroniques : sources, texte, voix et programmation ;</li>
                    <li>les consignes générales et les réglages d'écriture ;</li>
                    <li>les modèles choisis pour DeepSeek, ElevenLabs et Voxtral.</li>
                </ul>
                <p class="small text-body-secondary">
                    Ne sont jamais sauvegardés : les clés API, le fond musical et les réglages de son, les playlists,
                    les jingles, la bibliothèque et l'historique.
                </p>
                <button
                    type="button"
                    class="btn btn-primary"
                    :disabled="busy !== ''"
                    @click="exportBackup"
                >
                    {{ busy === 'export' ? 'Préparation…' : 'Exporter la configuration' }}
                </button>
            </div>

            <!-- Import -->
            <div class="col-lg-7">
                <h3 class="fs-5">
                    Importer
                </h3>
                <p class="small mb-2">
                    Choisissez un fichier de sauvegarde (de cette station ou d'une autre). Vous verrez son contenu et
                    choisirez quoi importer : rien n'est modifié avant votre confirmation.
                </p>
                <input
                    ref="fileInput"
                    type="file"
                    accept=".json,application/json"
                    class="form-control"
                    aria-label="Fichier de sauvegarde"
                    :disabled="busy !== ''"
                    @change="readFile"
                >

                <div
                    v-if="undoAt"
                    class="alert alert-secondary d-flex flex-wrap align-items-center gap-2 mt-3 mb-0"
                >
                    <span class="me-auto">Dernier import le {{ formatDate(undoAt) }}.</span>
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-danger"
                        :disabled="busy !== ''"
                        @click="undo"
                    >
                        Annuler cet import
                    </button>
                </div>
            </div>
        </div>

        <!-- Preview and choice -->
        <div
            v-if="preview"
            class="card mt-4"
        >
            <div class="card-header">
                <h3 class="card-title fs-5 mb-0">
                    Contenu de la sauvegarde
                </h3>
                <small class="text-body-secondary">
                    {{ preview.station ? `Station « ${preview.station} »` : 'Station inconnue' }}
                    <template v-if="preview.exported_at">
                        · exportée le {{ formatDate(preview.exported_at) }}
                    </template>
                    <template v-if="preview.plugin_version">
                        · plugin {{ preview.plugin_version }}
                    </template>
                </small>
            </div>
            <div class="card-body">
                <h4 class="fs-6">
                    Animateurs
                </h4>
                <p
                    v-if="!preview.hosts.length"
                    class="small text-body-secondary"
                >
                    Aucun animateur dans cette sauvegarde.
                </p>
                <div
                    v-for="item in preview.hosts"
                    :key="`h${item.index}`"
                    class="av-backup-item"
                >
                    <BackupItem
                        :item="item"
                        :choice="choices.hosts[item.index]"
                        :details="`${item.provider === 'voxtral' ? 'Voxtral' : 'ElevenLabs'} · ${item.prompts} prompt(s) · ${item.slots} tranche(s)`"
                        :id-prefix="`av-bk-h${item.index}`"
                    />
                </div>

                <h4 class="fs-6 mt-3">
                    Chroniques
                </h4>
                <p
                    v-if="!preview.chronicles.length"
                    class="small text-body-secondary"
                >
                    Aucune chronique dans cette sauvegarde.
                </p>
                <div
                    v-for="item in preview.chronicles"
                    :key="`c${item.index}`"
                    class="av-backup-item"
                >
                    <BackupItem
                        :item="item"
                        :choice="choices.chronicles[item.index]"
                        :details="`${item.voice} · ${item.sources} source(s)`"
                        :id-prefix="`av-bk-c${item.index}`"
                    />
                    <div
                        v-if="choices.chronicles[item.index].selected && hostNotChosen(item)"
                        class="small text-warning-emphasis ms-4"
                    >
                        Son animateur n'est pas coché : elle utilisera l'animateur du même nom sur cette station s'il
                        existe, sinon elle sera importée désactivée.
                    </div>
                </div>

                <h4 class="fs-6 mt-3">
                    Réglages généraux
                </h4>
                <div class="form-check">
                    <input
                        id="av-bk-writing"
                        v-model="choices.writing"
                        class="form-check-input"
                        type="checkbox"
                        :disabled="!preview.has_writing"
                    >
                    <label
                        class="form-check-label"
                        for="av-bk-writing"
                    >Consignes générales, écriture radio, langue, anti-répétition, limite quotidienne, mode économie et dictionnaire de prononciation</label>
                </div>
                <div class="form-check">
                    <input
                        id="av-bk-services"
                        v-model="choices.services"
                        class="form-check-input"
                        type="checkbox"
                        :disabled="!preview.has_services"
                    >
                    <label
                        class="form-check-label"
                        for="av-bk-services"
                    >Modèles DeepSeek, ElevenLabs et Voxtral (les clés API de cette station ne changent pas)</label>
                </div>
            </div>
            <div class="card-footer d-flex flex-wrap align-items-center gap-2">
                <button
                    type="button"
                    class="btn btn-primary"
                    :disabled="busy !== '' || !anything"
                    @click="importBackup"
                >
                    {{ busy === 'import' ? 'Import…' : 'Importer la sélection' }}
                </button>
                <button
                    type="button"
                    class="btn btn-secondary"
                    :disabled="busy !== ''"
                    @click="reset"
                >
                    Annuler
                </button>
                <small class="text-body-secondary ms-auto">
                    La configuration actuelle est gardée : l'import pourra être annulé.
                </small>
            </div>
        </div>

        <!-- Report of the last import -->
        <div
            v-if="report.length"
            class="alert alert-success mt-4 mb-0"
        >
            <strong>Import terminé.</strong>
            <ul class="mb-0 mt-1">
                <li
                    v-for="(line, i) in report"
                    :key="i"
                >
                    {{ line }}
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { computed, defineComponent, h, onMounted, reactive, ref } from "vue";

const props = defineProps({
    api: { type: Object, required: true },
    dirty: { type: Boolean, default: false },
});
const emit = defineEmits(["notice", "applied"]);

const busy = ref("");
const backup = ref(null);
const preview = ref(null);
const choices = reactive({ hosts: {}, chronicles: {}, writing: false, services: false });
const report = ref([]);
const undoAt = ref(null);
const fileInput = ref(null);

/** One line of the preview: checkbox, details, warnings and, if it exists here, replace or add. */
const BackupItem = defineComponent({
    props: { item: Object, choice: Object, details: String, idPrefix: String },
    setup(p) {
        return () => h("div", [
            h("div", { class: "d-flex flex-wrap align-items-center gap-2" }, [
                h("div", { class: "form-check mb-0" }, [
                    h("input", {
                        id: p.idPrefix, type: "checkbox", class: "form-check-input", checked: p.choice.selected,
                        onChange: (e) => { p.choice.selected = e.target.checked; },
                    }),
                    h("label", { class: "form-check-label fw-semibold", for: p.idPrefix }, p.item.name),
                ]),
                h("small", { class: "text-body-secondary" }, p.details + (p.item.enabled ? "" : " · désactivé")),
                p.item.match
                    ? h("select", {
                        class: "form-select form-select-sm w-auto ms-auto",
                        "aria-label": `Que faire de « ${p.item.name} »`,
                        disabled: !p.choice.selected,
                        value: p.choice.action,
                        onChange: (e) => { p.choice.action = e.target.value; },
                    }, [
                        h("option", { value: "replace" }, `Remplacer « ${p.item.match.name} »`),
                        h("option", { value: "add" }, "Ajouter comme nouveau"),
                    ])
                    : h("small", { class: "ms-auto text-body-secondary" }, "Nouveau sur cette station"),
            ]),
            ...p.item.warnings.map((w) => h("div", { class: "small text-warning-emphasis ms-4" }, w)),
        ]);
    },
});

const anything = computed(() => choices.writing || choices.services
    || Object.values(choices.hosts).some((c) => c.selected)
    || Object.values(choices.chronicles).some((c) => c.selected));

function formatDate(value) {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value
        : date.toLocaleString("fr-BE", { dateStyle: "long", timeStyle: "short" });
}

function hostNotChosen(item) {
    return item.host_index !== null && item.host_index !== false && !choices.hosts[item.host_index]?.selected;
}

async function exportBackup() {
    busy.value = "export";
    try {
        const data = await props.api.backupExport();
        const blob = new Blob([JSON.stringify(data.backup, null, 2)], { type: "application/json" });
        const url = URL.createObjectURL(blob);
        const link = document.createElement("a");
        link.href = url;
        link.download = data.filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        emit("notice", { type: "success", text: "Configuration exportée." });
    } catch (e) {
        emit("notice", { type: "error", text: e.message });
    } finally {
        busy.value = "";
    }
}

async function readFile(event) {
    const file = event.target.files?.[0];
    report.value = [];
    if (!file) return;
    busy.value = "read";
    try {
        if (file.size > 5 * 1024 * 1024) throw new Error("Ce fichier est trop gros pour être une sauvegarde.");
        let data;
        try {
            data = JSON.parse(await file.text());
        } catch {
            throw new Error("Ce fichier n'est pas une sauvegarde lisible (JSON attendu).");
        }
        const result = await props.api.backupPreview(data);
        backup.value = data;
        preview.value = result.preview;
        choices.hosts = {};
        choices.chronicles = {};
        for (const item of result.preview.hosts) {
            choices.hosts[item.index] = { selected: true, action: item.match ? "replace" : "add" };
        }
        for (const item of result.preview.chronicles) {
            choices.chronicles[item.index] = { selected: true, action: item.match ? "replace" : "add" };
        }
        choices.writing = false;
        choices.services = false;
    } catch (e) {
        reset();
        emit("notice", { type: "error", text: e.message });
    } finally {
        busy.value = "";
    }
}

function selection(list) {
    return Object.entries(list).filter(([, c]) => c.selected).map(([index, c]) => ({ index: Number(index), action: c.action }));
}

async function importBackup() {
    busy.value = "import";
    try {
        const result = await props.api.backupImport(backup.value, {
            hosts: selection(choices.hosts),
            chronicles: selection(choices.chronicles),
            writing: choices.writing,
            services: choices.services,
        });
        emit("applied", result);
        emit("notice", { type: "success", text: result.message });
        undoAt.value = result.undo_at;
        const lines = result.report;
        reset();
        report.value = lines;
    } catch (e) {
        emit("notice", { type: "error", text: e.message });
    } finally {
        busy.value = "";
    }
}

async function undo() {
    if (!window.confirm("Rétablir la configuration d'avant le dernier import ? Les changements faits depuis seront perdus.")) return;
    busy.value = "undo";
    try {
        const result = await props.api.backupUndo();
        emit("applied", result);
        emit("notice", { type: "success", text: result.message });
        undoAt.value = null;
        report.value = [];
    } catch (e) {
        emit("notice", { type: "error", text: e.message });
    } finally {
        busy.value = "";
    }
}

function reset() {
    backup.value = null;
    preview.value = null;
    if (fileInput.value) fileInput.value.value = "";
}

onMounted(async () => {
    try {
        undoAt.value = (await props.api.backupInfo()).undo_at;
    } catch {
        // Not essential.
    }
});
</script>
