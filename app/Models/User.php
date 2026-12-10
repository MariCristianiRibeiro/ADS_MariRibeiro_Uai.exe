<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'status', 'role', 'can_supervise', 'directorate_id', 'team_id', 'job_position_id', 'manager_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => 'string',
            'role' => 'string',
            'can_supervise' => 'boolean',
            'hourly_rate' => 'decimal:2',
        ];
    }

    public function isAdmin(): bool
    {
        return ($this->role ?? 'participant') === 'admin';
    }

    public function isHr(): bool
    {
        return ($this->role ?? 'participant') === 'hr';
    }

    public function participants()
    {
        return $this->hasMany(Participant::class);
    }

    public function participantProfile(): HasOne
    {
        return $this->hasOne(Participant::class, 'member_user_id');
    }

    public function meetings()
    {
        return $this->belongsToMany(Meeting::class, 'meeting_participants')
            ->withPivot(['id', 'role', 'invitation_status', 'confirmation_status', 'attendance_status'])
            ->withTimestamps();
    }

    public function meetingParticipants(): HasMany
    {
        return $this->hasMany(MeetingParticipant::class);
    }

    public function directorate()
    {
        return $this->belongsTo(Directorate::class);
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function jobPosition()
    {
        return $this->belongsTo(JobPosition::class);
    }

    public function accessProfiles(): BelongsToMany
    {
        return $this->belongsToMany(AccessProfile::class, 'user_profiles')->withTimestamps();
    }

    public function hasPermission(string $permission): bool
    {
        return $this->accessProfiles()->where('access_profiles.active', true)
            ->whereHas('permissions', fn ($query) => $query->where('permissions.name', $permission))
            ->exists();
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function directReports()
    {
        return $this->hasMany(User::class, 'manager_id');
    }

    public function supervisors()
    {
        return $this->belongsToMany(User::class, 'user_hierarchy', 'subordinate_user_id', 'supervisor_user_id')
            ->withPivot('relationship_type')
            ->withTimestamps();
    }

    public function subordinates()
    {
        return $this->belongsToMany(User::class, 'user_hierarchy', 'supervisor_user_id', 'subordinate_user_id')
            ->withPivot('relationship_type')
            ->withTimestamps();
    }

    public function hasSupervisor(User $supervisor): bool
    {
        return $this->supervisors()->whereKey($supervisor->id)->exists();
    }

    public function canViewCosts(): bool
    {
        return $this->hasPermission('reports.costs');
    }

    public function isManager(): bool
    {
        return in_array($this->role, ['manager', 'director', 'director_commercial', 'director_network', 'executive', 'admin'], true);
    }
}
