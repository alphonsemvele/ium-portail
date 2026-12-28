<?php 

use function Laravel\Folio\{name, middleware};
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use App\Models\Examen;
use App\Models\Cour;
use App\Models\User;
use App\Models\Note;
use App\Services\ClasseurNotes;

name('specialite.examens.notes');
middleware(['auth', 'verified']);

new class extends Component {
    use WithFileUploads;

    public $examen;
    public $cours;
    public $etudiants = [];
    public $notes = [];

    // Fichier Excel déposé pour import, et le bilan du dernier import.
    public $fichierImport;
    public ?array $resultatImport = null;

    public function mount($examenId, $coursId)
    {
        $user = auth()->user();

        $this->examen = Examen::findOrFail($examenId);
        $this->cours  = Cour::findOrFail($coursId);

        if ($this->cours->specialite_id !== $user->specialite_id) {
            abort(403, 'Accès non autorisé.');
        }

        // Exclut seulement les comptes supprimés : un étudiant désactivé doit
        // rester saisissable par l'enseignant.
        $this->etudiants = User::where('specialite_id', $user->specialite_id)
            ->where('role', 'student')
            ->where('status', '!=', 'failed')
            ->orderBy('name')
            ->get();

        $this->chargerNotes();
    }

    /**
     * Charge les notes de ce cours pour cet examen. On privilégie la note
     * propre au cours ; à défaut, une ancienne note sans cours rattaché.
     */
    public function chargerNotes(): void
    {
        $this->notes = [];
        foreach ($this->etudiants as $etudiant) {
            $note = Note::where('examen_id', $this->examen->id)
                        ->where('etudiant_id', $etudiant->id)
                        ->where(fn ($q) => $q->where('cours_id', $this->cours->id)->orWhereNull('cours_id'))
                        ->orderByRaw('cours_id IS NULL')
                        ->first();

            $this->notes[$etudiant->id] = [
                'cc'   => (float) ($note ? $note->cc   : 0),
                'exam' => (float) ($note ? $note->exam : 0),
            ];
        }
    }

    public function saveNotes()
    {
        foreach ($this->notes as $etudiantId => $noteData) {
            Note::updateOrCreate(
                [
                    'examen_id'   => $this->examen->id,
                    'etudiant_id' => $etudiantId,
                    'cours_id'    => $this->cours->id,
                ],
                [
                    'cc'   => (float) ($noteData['cc']   ?? 0),
                    'exam' => (float) ($noteData['exam'] ?? 0),
                ]
            );
        }

        $this->dispatch('notify', ['message' => 'Notes enregistrées !', 'type' => 'success']);
    }

    /** Télécharge le modèle Excel (liste des étudiants de ce cours à noter). */
    public function telechargerModele()
    {
        return ClasseurNotes::telecharger($this->examen, $this->cours);
    }

    /** Importe le classeur rempli et enregistre les notes. */
    public function importerNotes()
    {
        $this->validate(
            ['fichierImport' => 'required|file|mimes:xlsx,xls|max:5120'],
            [
                'fichierImport.required' => 'Choisissez d’abord un fichier Excel.',
                'fichierImport.mimes'    => 'Le fichier doit être un classeur Excel (.xlsx).',
                'fichierImport.max'      => 'Fichier trop volumineux (5 Mo maximum).',
            ]
        );

        $this->resultatImport = ClasseurNotes::importer(
            $this->examen,
            $this->cours,
            $this->fichierImport->getRealPath(),
            (int) auth()->id(),
        );

        $this->reset('fichierImport');
        $this->chargerNotes();

        if ($this->resultatImport['hors_cours'] ?? false) {
            $this->dispatch('notify', ['message' => 'Ce fichier correspond à un autre cours ou examen. Rien n’a été importé.', 'type' => 'error']);
        } else {
            $this->dispatch('notify', ['message' => $this->resultatImport['importees'].' note(s) importée(s).', 'type' => 'success']);
        }
    }

    public function getMoyenne($etudiantId)
    {
        $cc   = (float) ($this->notes[$etudiantId]['cc']   ?? 0);
        $exam = (float) ($this->notes[$etudiantId]['exam'] ?? 0);

        $creditCc   = (float) ($this->cours->credit_cc   ?? \App\Models\Reglage::ponderationCc());
        $creditExam = (float) ($this->cours->credit_exam ?? \App\Models\Reglage::ponderationExam());

        return round(($cc * $creditCc) + ($exam * $creditExam), 2);
    }
};

?>

<x-layouts.app header="true">
    @volt
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">

        <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4 mb-8">
                <div>
                    <h1 class="text-3xl font-bold text-gray-800">Saisie des Notes</h1>
                    <p class="text-gray-500">Examen : {{ $examen->titre ?? $examen->type_label }} • Cours : {{ $cours->name }} ({{ $cours->code }})</p>
                </div>
            </div>

        {{-- ─── Excel : modèle à distribuer & import ─── --}}
        <div class="bg-white rounded-xl shadow p-4 sm:p-5 mb-5 border border-emerald-100">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div>
                    <h2 class="text-base font-semibold text-gray-800 flex items-center gap-2">
                        <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                        </svg>
                        Saisie par fichier Excel
                    </h2>
                    <p class="text-sm text-gray-500 mt-1">
                        Téléchargez le modèle (déjà rempli des étudiants de ce cours), distribuez-le à l'enseignant,
                        puis réimportez-le pour enregistrer les notes.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    {{-- Télécharger le modèle --}}
                    <button type="button" wire:click="telechargerModele"
                        class="inline-flex items-center gap-2 px-4 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold rounded-xl transition shadow-sm">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
                        </svg>
                        Télécharger le modèle Excel
                    </button>

                    {{-- Importer un fichier rempli --}}
                    <div class="flex items-center gap-2">
                        <label class="inline-flex items-center gap-2 px-3 py-2.5 bg-white border border-gray-300 rounded-xl text-sm text-gray-600 cursor-pointer hover:bg-gray-50 transition">
                            <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M9 19l3 3m0 0l3-3m-3 3V10"/>
                            </svg>
                            <span wire:loading.remove wire:target="fichierImport">
                                {{ $fichierImport ? $fichierImport->getClientOriginalName() : 'Choisir un fichier…' }}
                            </span>
                            <span wire:loading wire:target="fichierImport">Chargement…</span>
                            <input type="file" wire:model="fichierImport" accept=".xlsx,.xls" class="hidden">
                        </label>
                        <button type="button" wire:click="importerNotes"
                            wire:loading.attr="disabled" wire:target="importerNotes,fichierImport"
                            class="inline-flex items-center gap-2 px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold rounded-xl transition shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">
                            <span wire:loading.remove wire:target="importerNotes">Importer</span>
                            <span wire:loading wire:target="importerNotes">Import…</span>
                        </button>
                    </div>
                </div>
            </div>

            @error('fichierImport')
                <p class="mt-3 text-sm text-red-600">{{ $message }}</p>
            @enderror

            {{-- Bilan du dernier import --}}
            @if ($resultatImport)
                @if ($resultatImport['hors_cours'] ?? false)
                    <div class="mt-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700">
                        Ce fichier correspond à un <strong>autre cours ou examen</strong>. Aucune note n'a été importée —
                        vérifiez que c'est bien le modèle de <strong>{{ $cours->code }} — {{ $cours->name }}</strong>.
                    </div>
                @else
                    <div class="mt-4 p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-sm text-emerald-800">
                        <p class="font-semibold">✓ {{ $resultatImport['importees'] }} note(s) enregistrée(s).</p>
                        @if (!empty($resultatImport['ignorees']))
                            <p class="mt-1 text-amber-700">Ignorés ({{ count($resultatImport['ignorees']) }}) :
                                {{ implode(' · ', array_slice($resultatImport['ignorees'], 0, 10)) }}{{ count($resultatImport['ignorees']) > 10 ? '…' : '' }}</p>
                        @endif
                        @if (!empty($resultatImport['erreurs']))
                            <p class="mt-1 text-red-700">Lignes en erreur ({{ count($resultatImport['erreurs']) }}) :
                                {{ implode(' · ', array_slice($resultatImport['erreurs'], 0, 10)) }}{{ count($resultatImport['erreurs']) > 10 ? '…' : '' }}</p>
                        @endif
                    </div>
                @endif
            @endif
        </div>

        <div class="bg-white rounded-xl shadow p-4 sm:p-5">
            <h2 class="text-base font-semibold text-gray-800 mb-3">Notes des étudiants</h2>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-separate border-spacing-y-2">
                    <thead>
                        <tr class="bg-gray-100 rounded-lg">
                            <th class="p-4 text-sm font-medium text-gray-600">Étudiant</th>
                            <th class="p-4 text-sm font-medium text-gray-600">Matricule</th>
                            <th class="p-4 text-sm font-medium text-gray-600">Note CC (/20)</th>
                            <th class="p-4 text-sm font-medium text-gray-600">Note Examen (/20)</th>
                            <th class="p-4 text-sm font-medium text-gray-600">Moyenne Pondérée</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($etudiants as $etudiant)
                            <tr class="bg-gray-50 rounded-lg">
                                <td class="p-4 font-medium">{{ $etudiant->name }} {{ $etudiant->lastname ?? '' }}</td>
                                <td class="p-4 font-mono">{{ $etudiant->matricule ?? '—' }}</td>
                                <td class="p-4">
                                    <input type="number" step="0.25" min="0" max="20"
                                           wire:model.live.debounce.500ms="notes.{{ $etudiant->id }}.cc"
                                           class="w-20 p-2 border rounded text-center focus:ring-indigo-500">
                                </td>
                                <td class="p-4">
                                    <input type="number" step="0.25" min="0" max="20"
                                           wire:model.live.debounce.500ms="notes.{{ $etudiant->id }}.exam"
                                           class="w-20 p-2 border rounded text-center focus:ring-indigo-500">
                                </td>
                                <td class="p-4 font-medium text-center">
                                    {{ number_format($this->getMoyenne($etudiant->id), 2) }}
                                    <span class="{{ $this->getMoyenne($etudiant->id) >= 10 ? 'text-green-600' : 'text-red-600' }}">
                                        / 20
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="p-8 text-center text-gray-500">
                                    Aucun étudiant inscrit dans cette spécialité.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-8 flex justify-end space-x-4">
                <a href="/specialite/examens" class="px-6 py-3 bg-gray-200 text-gray-700 rounded-xl hover:bg-gray-300 transition">
                    Retour aux examens
                </a>
                <button wire:click="saveNotes" class="px-6 py-3 bg-indigo-600 text-white rounded-xl hover:bg-indigo-700 transition">
                    Enregistrer les notes
                </button>
            </div>
        </div>

    </div>
@endvolt
</x-layouts.app>