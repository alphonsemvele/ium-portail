<?php
use function Laravel\Folio\{name, middleware};
use Livewire\Volt\Component;
use App\Models\Note;

name('barbillard.index');
middleware(['auth', 'verified', 'role']);

new class extends Component {
    public $sessions = [];
    public array $globalStats = ['moy' => null, 'credits' => 0, 'valides' => 0, 'matieres' => 0];
    public $filiere;

    public function mount()
    {
        $user = auth()->user()->load('filiere', 'specialite');
        $this->filiere = $user->filiere?->name ?? $user->specialite?->name;

        $notes = Note::where('etudiant_id', $user->id)->with(['cours.ue', 'examen'])->get();

        $sessions = [];
        $sumMoy = 0; $countMoy = 0; $totCredits = 0; $totValides = 0;

        foreach ($notes as $note) {
            $cours = $note->cours;
            if (!$cours) continue;

            $examFinal = ($note->rattrapage !== null && $note->rattrapage > ($note->exam ?? 0))
                ? $note->rattrapage : $note->exam;
            $moy = ($note->cc !== null && $examFinal !== null)
                ? round((float) ($cours->credit_cc ?? \App\Models\Reglage::ponderationCc()) * $note->cc + (float) ($cours->credit_exam ?? \App\Models\Reglage::ponderationExam()) * $examFinal, 2)
                : ($note->valeur !== null ? (float) $note->valeur : null);

            $credit = (int) ($cours->credit ?? 0);
            $valide = $moy !== null && $moy >= 10;

            $sk = $note->examen->id ?? 0;
            $st = $note->examen?->libelleAffiche() ?? 'Session non définie';
            if (!isset($sessions[$sk])) $sessions[$sk] = ['titre' => $st, 'ues' => [], 'credits' => 0, 'valides' => 0];

            $uk = $cours->ue->id ?? 0;
            $un = $cours->ue->name ?? 'Autres matières';
            $uc = $cours->ue->code ?? '';
            if (!isset($sessions[$sk]['ues'][$uk])) $sessions[$sk]['ues'][$uk] = ['name' => $un, 'code' => $uc, 'lignes' => []];

            $sessions[$sk]['ues'][$uk]['lignes'][] = [
                'nom' => $cours->name, 'cc' => $note->cc, 'exam' => $note->exam,
                'ratt' => $note->rattrapage, 'moy' => $moy, 'cote' => $this->cote($moy !== null ? $moy * 5 : null),
                'credit' => $credit, 'valide' => $valide,
            ];
            $sessions[$sk]['credits'] += $credit;
            if ($valide) $sessions[$sk]['valides'] += $credit;

            if ($moy !== null) { $sumMoy += $moy; $countMoy++; }
            $totCredits += $credit;
            if ($valide) $totValides += $credit;
        }

        $this->sessions = $sessions;
        $this->globalStats = [
            'moy' => $countMoy ? round($sumMoy / $countMoy, 2) : null,
            'credits' => $totCredits, 'valides' => $totValides, 'matieres' => $countMoy,
        ];
    }

    private function cote($n100): string
    {
        if ($n100 === null) return '—';
        $n = (float) $n100;
        return match (true) {
            $n >= 80 => 'A',  $n >= 75 => 'A-', $n >= 70 => 'B+', $n >= 65 => 'B', $n >= 60 => 'B-',
            $n >= 55 => 'C+', $n >= 50 => 'C',  $n >= 45 => 'C-', $n >= 40 => 'D+', $n >= 33 => 'D',
            $n >= 27 => 'E',  default => 'F',
        };
    }
};
?>

<x-layouts.app header="true">
    @volt
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">

            <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4 mb-8">
                <div>
                    <h1 class="text-3xl font-bold text-gray-800">Barbillard</h1>
                    <p class="text-gray-500">Vos notes et résultats @if($filiere)— {{ $filiere }} @endif</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @if (count($sessions))
                        <a href="{{ route('releve.mine') }}" class="inline-flex items-center gap-2 px-4 py-2.5 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700">Relevé du dernier semestre</a>
                    @endif
                </div>
            </div>

            {{-- ══ MES NOTES ══ --}}
            <h2 class="text-lg font-bold text-gray-700 mb-3 flex items-center gap-2">
                <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                Mes Notes &amp; Résultats
            </h2>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
                    <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">Moyenne générale</p>
                    <p class="mt-1 text-3xl font-bold {{ ($globalStats['moy'] ?? 0) >= 10 ? 'text-emerald-600' : 'text-gray-800' }}">
                        {{ $globalStats['moy'] !== null ? number_format($globalStats['moy'], 2) : '—' }}<span class="text-base text-gray-400">/20</span>
                    </p>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
                    <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">Crédits validés</p>
                    <p class="mt-1 text-3xl font-bold text-emerald-600">{{ $globalStats['valides'] }}<span class="text-base text-gray-400">/{{ $globalStats['credits'] }}</span></p>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
                    <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">Matières notées</p>
                    <p class="mt-1 text-3xl font-bold text-gray-800">{{ $globalStats['matieres'] }}</p>
                </div>
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5">
                    <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide">Filière</p>
                    <p class="mt-2 text-sm font-medium text-gray-600">{{ $filiere ?? 'Non définie' }}</p>
                </div>
            </div>

            @forelse ($sessions as $sessionId => $session)
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden mb-6">
                    <div class="px-6 py-4 bg-emerald-50 border-b border-emerald-100 flex items-center justify-between">
                        <h3 class="text-base font-bold text-emerald-800">{{ $session['titre'] }}</h3>
                        <div class="flex items-center gap-3">
                            <span class="text-sm font-semibold text-emerald-700">{{ $session['valides'] }}/{{ $session['credits'] }} crédits validés</span>
                            {{-- Le relevé porte sur ce semestre, et sur lui seul. --}}
                            <a href="{{ route('releve.mine', ['session' => $sessionId]) }}"
                               class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-white border border-emerald-200 text-emerald-700 rounded-lg text-xs font-semibold hover:bg-emerald-100">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3M3 17V7a2 2 0 012-2h5l2 2h7a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2z"/></svg>
                                Relevé PDF
                            </a>
                        </div>
                    </div>
                    <div class="p-4 sm:p-6 space-y-6">
                        @foreach ($session['ues'] as $ue)
                            <div>
                                <h4 class="text-sm font-bold text-gray-700 mb-2 flex items-center gap-2">
                                    <span class="inline-block px-2 py-0.5 rounded bg-gray-100 text-gray-500 text-xs font-mono">{{ $ue['code'] ?: 'UE' }}</span>
                                    {{ $ue['name'] }}
                                </h4>
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm">
                                        <thead>
                                            <tr class="text-xs text-gray-500 border-b border-gray-100">
                                                <th class="py-2 px-3 text-left font-medium">Matière</th>
                                                <th class="py-2 px-3 text-center font-medium">CC</th>
                                                <th class="py-2 px-3 text-center font-medium">Examen</th>
                                                <th class="py-2 px-3 text-center font-medium">Ratt.</th>
                                                <th class="py-2 px-3 text-center font-medium">Moy./20</th>
                                                <th class="py-2 px-3 text-center font-medium">Cote</th>
                                                <th class="py-2 px-3 text-center font-medium">Crédits</th>
                                                <th class="py-2 px-3 text-center font-medium">Décision</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-50">
                                            @foreach ($ue['lignes'] as $l)
                                                <tr class="hover:bg-gray-50/60">
                                                    <td class="py-2.5 px-3 text-gray-800">{{ $l['nom'] }}</td>
                                                    <td class="py-2.5 px-3 text-center text-gray-600">{{ $l['cc'] !== null ? number_format($l['cc'], 2) : '—' }}</td>
                                                    <td class="py-2.5 px-3 text-center text-gray-600">{{ $l['exam'] !== null ? number_format($l['exam'], 2) : '—' }}</td>
                                                    <td class="py-2.5 px-3 text-center text-amber-600">{{ $l['ratt'] !== null ? number_format($l['ratt'], 2) : '—' }}</td>
                                                    <td class="py-2.5 px-3 text-center font-bold {{ $l['moy'] !== null ? ($l['moy'] >= 10 ? 'text-emerald-600' : 'text-red-500') : 'text-gray-400' }}">{{ $l['moy'] !== null ? number_format($l['moy'], 2) : '—' }}</td>
                                                    <td class="py-2.5 px-3 text-center text-gray-600 font-mono">{{ $l['cote'] }}</td>
                                                    <td class="py-2.5 px-3 text-center text-gray-600">{{ $l['credit'] }}</td>
                                                    <td class="py-2.5 px-3 text-center">
                                                        @if ($l['moy'] === null)
                                                            <span class="inline-block px-2 py-0.5 rounded-full text-xs bg-gray-100 text-gray-500">En attente</span>
                                                        @elseif ($l['valide'])
                                                            <span class="inline-block px-2 py-0.5 rounded-full text-xs bg-emerald-100 text-emerald-700 font-medium">Validé</span>
                                                        @else
                                                            <span class="inline-block px-2 py-0.5 rounded-full text-xs bg-red-100 text-red-600 font-medium">Non validé</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @empty
                <div class="bg-white rounded-2xl shadow-sm p-12 text-center text-gray-400 mb-6">
                    <svg class="w-14 h-14 mx-auto mb-3 text-gray-200" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    <p class="font-medium text-gray-500">Aucune note disponible pour le moment.</p>
                    <p class="text-sm mt-1">Vos résultats apparaîtront ici dès leur saisie par vos enseignants.</p>
                </div>
            @endforelse
        </div>
    @endvolt
</x-layouts.app>
