<?php

namespace App\Http\Controllers;

use App\Models\AccessProfile;
use App\Models\Directorate;
use App\Models\JobPosition;
use App\Models\Meeting;
use App\Models\Participant;
use App\Models\Team;
use App\Models\User;
use App\Services\AccessControlService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserManagementController extends Controller
{
    public function index(Request $request): View
    {
        $query = User::with(['supervisors' => fn ($query) => $query->orderBy('name')])
            ->orderByRaw("CASE WHEN status = 'inactive' THEN 1 ELSE 0 END")
            ->latest();

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($query) use ($search) {
                $term = '%'.mb_strtolower($search).'%';
                $query->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term]);
            });
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $users = $query->paginate(10)->withQueryString();

        return view('users.index', [
            'users' => $users,
            'search' => $request->search ?? '',
            'statusFilter' => $request->status ?? 'all',
        ]);
    }

    public function create(): View
    {
        return view('users.create', $this->structureOptions());
    }

    public function store(Request $request, AccessControlService $accessControl): RedirectResponse
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'status' => ['required', 'in:active,inactive,pending,pending_finance'],
            'role' => ['required', 'in:admin,hr,executive,director,director_commercial,director_network,manager,participant'],
            'can_supervise' => ['sometimes', 'boolean'],
            'directorate_id' => ['nullable', 'integer', 'exists:directorates,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'job_position_id' => ['nullable', 'integer', Rule::exists('job_positions', 'id')->where('active', true)],
            'profile_ids' => ['nullable', 'array'],
            'profile_ids.*' => ['integer', 'distinct', Rule::exists('access_profiles', 'id')->where('active', true)],
            'supervisor_ids' => ['nullable', 'array', 'max:2'],
            'supervisor_ids.*' => ['nullable', 'integer', 'exists:users,id'],
        ];

        $validated = $request->validate($rules);
        $validated['can_supervise'] = $request->boolean('can_supervise');

        $supervisorIds = collect($validated['supervisor_ids'] ?? [])->filter()->unique()->values();
        $this->validateSupervisors($validated['role'], $supervisorIds);

        DB::transaction(function () use ($validated, $supervisorIds, $request, $accessControl): void {
            $user = User::create([
                ...collect($validated)->except('supervisor_ids', 'profile_ids', 'password')->all(),
                'password' => Hash::make($validated['password']),
            ]);

            $this->syncSupervisors($user, $supervisorIds);
            $accessControl->syncUserProfiles($request->user(), $user, $validated['profile_ids'] ?? []);
            if (! empty($validated['profile_ids'])) {
                Log::notice('Access profiles assigned to user', ['actor_id' => auth()->id(), 'user_id' => $user->id, 'profile_ids' => $validated['profile_ids']]);
            }

            if ($user->role !== 'admin') {
                $participant = Participant::query()->where('email', $user->email)->first();
                $participantAttributes = [
                    'member_user_id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $user->status === 'pending_finance' ? 'pending' : $user->status,
                    'role' => $user->role,
                ];

                if ($participant !== null) {
                    if ($participant->member_user_id !== null && $participant->member_user_id !== $user->id) {
                        throw ValidationException::withMessages(['email' => 'Este e-mail já está vinculado a outro acesso.']);
                    }

                    $participant->update($participantAttributes);
                } else {
                    $user->participants()->create($participantAttributes);
                }
            }
        });

        return redirect()->route('users.index')->with('success', 'Usuário cadastrado com sucesso.');
    }

    public function edit(User $user): View
    {
        return view('users.edit', [
            'user' => $user,
            'supervisors' => $user->supervisors,
            'selectedProfileIds' => $user->accessProfiles->modelKeys(),
            ...$this->structureOptions($user->id),
        ]);
    }

    public function update(Request $request, User $user, AccessControlService $accessControl): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'status' => ['required', 'in:active,inactive,pending,pending_finance'],
            'role' => ['required', 'in:admin,hr,executive,director,director_commercial,director_network,manager,participant'],
            'can_supervise' => ['sometimes', 'boolean'],
            'directorate_id' => ['nullable', 'integer', 'exists:directorates,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'job_position_id' => ['nullable', 'integer', Rule::exists('job_positions', 'id')->where(function ($query) use ($user) {
                $query->where('active', true)->orWhere('id', $user->job_position_id);
            })],
            'profile_ids' => ['nullable', 'array'],
            'clear_profiles' => ['sometimes', 'boolean'],
            'profile_ids.*' => ['integer', 'distinct', Rule::exists('access_profiles', 'id')->where(function ($query) use ($user) {
                $query->where('active', true)->orWhereIn('id', $user->accessProfiles()->select('access_profiles.id'));
            })],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'supervisor_ids' => ['nullable', 'array', 'max:2'],
            'supervisor_ids.*' => ['nullable', 'integer', 'exists:users,id', 'different:'.$user->id],
        ]);

        if (array_key_exists('can_supervise', $validated)) {
            $validated['can_supervise'] = $request->boolean('can_supervise');
        }
        $supervisorIds = collect($validated['supervisor_ids'] ?? [])->filter()->unique()->values();
        if ($user->is(auth()->user()) && ($validated['role'] !== $user->role || array_key_exists('job_position_id', $validated) || array_key_exists('profile_ids', $validated) || ! empty($validated['clear_profiles']) || (array_key_exists('can_supervise', $validated) && $validated['can_supervise'] !== $user->can_supervise))) {
            throw ValidationException::withMessages(['profile_ids' => 'Você não pode alterar seus próprios acessos ou cargo.']);
        }
        if ($user->role === 'admin' && $validated['role'] !== 'admin' && User::where('role', 'admin')->count() <= 1) {
            throw ValidationException::withMessages(['role' => 'O último administrador não pode perder o acesso administrativo.']);
        }
        $this->validateSupervisors($validated['role'], $supervisorIds, $user->id, $user->role !== 'manager' && $validated['role'] === 'manager');
        DB::transaction(function () use ($validated, $user, $supervisorIds, $request, $accessControl): void {
            $user->update(collect($validated)->except('supervisor_ids', 'profile_ids', 'clear_profiles')->all());
            $this->syncSupervisors($user, $supervisorIds);
            if (! empty($validated['clear_profiles'])) {
                $accessControl->syncUserProfiles($request->user(), $user, []);
                Log::notice('Access profiles removed from user', ['actor_id' => auth()->id(), 'user_id' => $user->id]);
            } elseif (! empty($validated['profile_ids'])) {
                $accessControl->syncUserProfiles($request->user(), $user, $validated['profile_ids']);
                Log::notice('Access profiles updated for user', ['actor_id' => auth()->id(), 'user_id' => $user->id, 'profile_ids' => $validated['profile_ids']]);
            }

            if ($user->role !== 'admin') {
                $participantAttributes = [
                    'member_user_id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $user->status === 'pending_finance' ? 'pending' : $user->status,
                    'role' => $user->role,
                ];

                $participant = $user->participantProfile()->first();
                if ($participant !== null) {
                    $participant->update($participantAttributes);
                } else {
                    $user->participants()->create($participantAttributes);
                }
            }
        });

        return redirect()->route('users.index')->with('success', 'Usuário atualizado com sucesso.');
    }

    public function destroy(User $user): RedirectResponse
    {
        abort_unless(auth()->user()->can('manage-users'), 403);

        if ($user->is(auth()->user())) {
            return redirect()->route('users.index')->withErrors(['user' => 'NÃ£o Ã© possÃ­vel excluir sua prÃ³pria conta.']);
        }

        if ($user->role === 'admin' && User::where('role', 'admin')->count() <= 1) {
            return redirect()->route('users.index')->withErrors(['user' => 'O Ãºltimo administrador nÃ£o pode ser excluÃ­do.']);
        }

        $hasLinkedHistory = Meeting::where('user_id', $user->id)->exists()
            || $user->meetings()->exists()
            || $user->meetingParticipants()->exists()
            || $user->participants()->exists()
            || $user->participantProfile()->exists()
            || $user->subordinates()->exists()
            || $user->supervisors()->exists();

        if ($hasLinkedHistory) {
            return redirect()->route('users.index')->withErrors(['user' => 'Esta conta possui participantes, reuniÃµes ou histÃ³ricos vinculados. Altere o status para inativo para preservar os dados.']);
        }

        $user->delete();

        return redirect()->route('users.index')->with('success', 'Conta removida com sucesso.');
    }

    private function structureOptions(?int $exceptUserId = null): array
    {
        return [
            'availableSupervisors' => User::when($exceptUserId, fn ($query) => $query->where('id', '<>', $exceptUserId))
                ->where('can_supervise', true)
                ->where('status', 'active')
                ->orderBy('name')
                ->get(),
            'directorates' => Directorate::where('active', true)->orderBy('name')->get(),
            'teams' => Team::where('active', true)->orderBy('name')->get(),
            'jobPositions' => JobPosition::where('active', true)->orWhere('id', User::find($exceptUserId)?->job_position_id)->orderBy('name')->get(),
            'accessProfiles' => AccessProfile::where('active', true)
                ->when($exceptUserId, fn ($query) => $query->orWhereIn('id', User::find($exceptUserId)?->accessProfiles()->select('access_profiles.id') ?? []))
                ->orderBy('name')->get(),
        ];
    }

    private function validateSupervisors(string $role, $supervisorIds, ?int $userId = null, bool $requireSupervisor = true): void
    {
        if ($requireSupervisor && $role === 'manager' && $supervisorIds->isEmpty()) {
            throw ValidationException::withMessages(['supervisor_ids' => 'Gestores precisam ter pelo menos um superior responsável ativo.']);
        }

        $supervisors = User::whereKey($supervisorIds)->get();
        if ($supervisors->contains(fn (User $supervisor) => $userId === $supervisor->id || ! $supervisor->can_supervise || $supervisor->status !== 'active')) {
            throw ValidationException::withMessages(['supervisor_ids' => 'Os superiores selecionados precisam estar ativos e habilitados como responsáveis.']);
        }
    }

    private function syncSupervisors(User $user, $supervisorIds): void
    {
        $supervisors = User::whereKey($supervisorIds)->get();
        $relationships = $supervisors->mapWithKeys(fn (User $supervisor) => [
            $supervisor->id => ['relationship_type' => match ([$user->role, $supervisor->role]) {
                ['director', 'executive'] => 'executive_director',
                ['director_commercial', 'executive'] => 'executive_director_commercial',
                ['director', 'director'], ['director_commercial', 'director'] => 'director_director',
                ['director_network', 'director_commercial'] => 'commercial_director_network',
                ['manager', 'director_commercial'] => 'commercial_director_manager',
                ['manager', 'director_network'] => 'network_director_manager',
                ['participant', 'manager'] => 'manager_collaborator',
                ['participant', 'director_network'] => 'network_director_collaborator',
                default => 'hierarchical_supervision',
            }],
        ])->all();
        $user->supervisors()->sync($relationships);
    }
}
