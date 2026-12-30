<template>
    <div>
        <p class="form-text mt-0">
            Pour les noms ou les mots mal prononcés par les voix. Écrivez la prononciation « comme ça se dit »,
            par exemple Stromae → Stro-maé, Kortrijk → Kort-reïk, RTBF → R. T. B. F., km/h → kilomètres-heure.
            Le remplacement se fait juste avant la lecture par la voix, pour les interventions comme pour les
            chroniques et pour tous les animateurs : le texte écrit (historique) garde le vrai mot. Seuls les mots
            entiers sont remplacés. Les clips déjà générés (bibliothèque) gardent l'ancienne prononciation.
        </p>

        <div class="d-flex flex-wrap align-items-end gap-2 mb-2">
            <button
                type="button"
                class="btn btn-sm btn-outline-primary"
                @click="add"
            >
                + Ajouter un mot
            </button>
            <input
                v-if="list.length > 8"
                v-model.trim="filter"
                type="search"
                class="form-control form-control-sm w-auto"
                placeholder="Rechercher…"
                aria-label="Rechercher dans le dictionnaire"
                @input="page = 1"
            >
            <div
                v-if="list.length"
                class="ms-auto d-flex align-items-center gap-2"
            >
                <label
                    class="small text-body-secondary"
                    for="av-pr-voice"
                >Écouter avec la voix de</label>
                <select
                    id="av-pr-voice"
                    v-model="hostId"
                    class="form-select form-select-sm w-auto"
                >
                    <option
                        v-if="!voices.length"
                        value=""
                    >
                        Aucun animateur avec une voix
                    </option>
                    <option
                        v-for="h in voices"
                        :key="h.id"
                        :value="h.id"
                    >
                        {{ h.name }}
                    </option>
                </select>
            </div>
        </div>

        <p
            v-if="!list.length"
            class="small text-body-secondary mb-0"
        >
            Le dictionnaire est vide.
        </p>
        <div
            v-else
            class="table-responsive"
        >
            <table class="table table-sm align-middle mb-1">
                <thead>
                    <tr>
                        <th scope="col">
                            Mot ou expression écrit
                        </th>
                        <th scope="col">
                            Prononciation
                        </th>
                        <th
                            scope="col"
                            class="text-center"
                            title="Remplacer seulement si les majuscules sont identiques"
                        >
                            Majuscules
                        </th>
                        <th scope="col">
                            <span class="visually-hidden">Actions</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="entry in shown"
                        :key="entry.id || entry._k"
                    >
                        <td>
                            <input
                                v-model="entry.word"
                                class="form-control form-control-sm"
                                maxlength="100"
                                placeholder="Ex. Stromae"
                                aria-label="Mot écrit"
                            >
                        </td>
                        <td>
                            <input
                                v-model="entry.say"
                                class="form-control form-control-sm"
                                maxlength="200"
                                placeholder="Ex. Stro-maé"
                                aria-label="Prononciation"
                            >
                        </td>
                        <td class="text-center">
                            <input
                                v-model="entry.case_sensitive"
                                class="form-check-input"
                                type="checkbox"
                                :aria-label="`Respecter les majuscules pour ${entry.word || 'ce mot'}`"
                            >
                        </td>
                        <td class="text-nowrap text-end">
                            <button
                                type="button"
                                class="btn btn-sm btn-outline-secondary me-1"
                                :disabled="busy !== null || !entry.say.trim() || !hostId"
                                :aria-label="`Écouter la prononciation de ${entry.word || 'ce mot'}`"
                                @click="listen(entry)"
                            >
                                {{ busy === entry ? '…' : 'Écouter' }}
                            </button>
                            <button
                                type="button"
                                class="btn btn-sm btn-outline-danger"
                                :aria-label="`Supprimer ${entry.word || 'cette ligne'}`"
                                @click="remove(entry)"
                            >
                                ×
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pager
            v-if="filtered.length > PER_PAGE"
            label="Pages du dictionnaire"
            :page="page"
            :per-page="PER_PAGE"
            :total="filtered.length"
            @update:page="(p) => (page = p)"
        />
        <audio
            v-if="audio"
            :src="audio"
            controls
            autoplay
            class="w-100 mt-2"
        />
        <div class="form-text">
            Un essai coûte quelques dizaines de caractères. Si le résultat ne convient pas, essayez une autre
            écriture : tirets entre les syllabes, accents, lettres doublées. Pensez à enregistrer.
        </div>
    </div>
</template>

<script setup>
import { computed, ref } from "vue";
import Pager from "./Pager.vue";

const props = defineProps({
    // settings.pronunciations, edited in place.
    list: { type: Array, required: true },
    hosts: { type: Array, required: true },
    api: { type: Object, required: true },
});
const emit = defineEmits(["notice"]);

const PER_PAGE = 20;
const filter = ref("");
const page = ref(1);
const busy = ref(null);
const audio = ref("");

const voices = computed(() => props.hosts.filter((h) => h.id && (h.provider === "voxtral"
    ? (h.voxtral?.mode === "sample" ? h.voxtral.sample_media : h.voxtral?.voice_id)
    : h.voice_id)));
const hostId = ref(voices.value.find((h) => h.enabled)?.id || voices.value[0]?.id || "");

const filtered = computed(() => {
    const q = filter.value.toLowerCase();
    return q === "" ? props.list
        : props.list.filter((e) => `${e.word} ${e.say}`.toLowerCase().includes(q));
});
const shown = computed(() => {
    const pages = Math.max(1, Math.ceil(filtered.value.length / PER_PAGE));
    const current = Math.min(page.value, pages);
    return filtered.value.slice((current - 1) * PER_PAGE, current * PER_PAGE);
});

let counter = 0;
function add() {
    filter.value = "";
    page.value = 1;
    props.list.unshift({ id: "", _k: `new${++counter}`, word: "", say: "", case_sensitive: false });
}

function remove(entry) {
    const index = props.list.indexOf(entry);
    if (index >= 0) props.list.splice(index, 1);
}

async function listen(entry) {
    busy.value = entry;
    audio.value = "";
    try {
        audio.value = (await props.api.tryPronunciation(entry.say, hostId.value)).audio;
    } catch (e) {
        emit("notice", { type: "error", text: e.message });
    } finally {
        busy.value = null;
    }
}
</script>
