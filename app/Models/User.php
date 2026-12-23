<?php

namespace App\Models;

use App\Enums\RoleUtilisateur;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password',
        'initiales', 'telephone', 'avatar', 'actif', 'notifications_email',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at'   => 'datetime',
            'password'            => 'hashed',
            'actif'               => 'boolean',
            'notifications_email' => 'boolean',
        ];
    }

    // Relations
    public function dossiersRediges()
    {
        return $this->hasMany(Dossier::class, 'redacteur_id');
    }

    public function dossiersRevises()
    {
        return $this->hasMany(Dossier::class, 'reviseur_id');
    }

    public function dossiersNotaries()
    {
        return $this->hasMany(Dossier::class, 'notaire_id');
    }

    public function activites()
    {
        return $this->hasMany(JournalActivite::class);
    }

    public function roles()
    {
        return $this->hasMany(UserRole::class);
    }

    public function otpCodes()
    {
        return $this->hasMany(UserOtpCode::class);
    }

    public function trustedDevices()
    {
        return $this->hasMany(UserTrustedDevice::class);
    }

    // Scopes
    public function scopeWithRole(\Illuminate\Database\Eloquent\Builder $query, RoleUtilisateur|string|array $roles): \Illuminate\Database\Eloquent\Builder
    {
        $values = collect(is_array($roles) ? $roles : [$roles])
            ->map(fn ($r) => $r instanceof RoleUtilisateur ? $r->value : $r)
            ->all();

        return $query->whereHas('roles', fn ($q) => $q->whereIn('role', $values));
    }

    // Helpers rôles
    public function roleValues(): array
    {
        return $this->roles->pluck('role')->map(fn ($r) => $r->value)->all();
    }

    public function roleLabels(): array
    {
        return $this->roles->pluck('role')->map(fn ($r) => $r->label())->all();
    }

    public function hasRole(RoleUtilisateur|string $role): bool
    {
        $value = $role instanceof RoleUtilisateur ? $role->value : $role;

        return in_array($value, $this->roleValues(), true);
    }

    public function hasAnyRole(array $roles): bool
    {
        $values = array_map(fn ($r) => $r instanceof RoleUtilisateur ? $r->value : $r, $roles);

        return (bool) array_intersect($values, $this->roleValues());
    }

    public function syncRoles(array $roles): void
    {
        $values = collect($roles)
            ->map(fn ($r) => $r instanceof RoleUtilisateur ? $r->value : $r)
            ->unique()
            ->values();

        $this->roles()->delete();
        $this->roles()->createMany($values->map(fn ($v) => ['role' => $v])->all());
        $this->unsetRelation('roles');
    }

    public function estAdministrateur(): bool
    {
        return $this->hasRole(RoleUtilisateur::Administrateur);
    }

    /** Une seule écriture en base : l'unicité se juge sur des capitales, et '' serait une valeur. */
    public function setInitialesAttribute(?string $value): void
    {
        $value = mb_strtoupper(trim((string) $value));
        $this->attributes['initiales'] = $value === '' ? null : $value;
    }

    /**
     * Les initiales **saisies par l'étude**, ou null — jamais la dérivation ci-dessous, qui n'est
     * qu'un repli d'affichage : « Mariame Sylla » et « Moussa Sow » donnent toutes deux MS.
     */
    public function initialesSaisies(): ?string
    {
        return $this->attributes['initiales'] ?? null;
    }

    /**
     * Initiales, dérivées du nom quand la colonne est vide.
     *
     * ⚠️ `mb_substr` et non `$w[0]` : l'indexation d'une chaîne PHP rend un **octet**, et la
     * première lettre d'un prénom accentué — Éric, Élodie, Étienne — en occupe deux. On
     * obtenait donc un demi-caractère, et `json_encode()` renvoyait `false` : toute réponse
     * portant ces initiales partait en 500, sans que le message nomme le nom en cause.
     *
     * Trouvé le 2026-09-24 par un test qui échouait au hasard, selon les noms que Faker
     * tirait en locale `fr_FR`. Zéro cas en base à cette date : le défaut était latent, pas
     * actif. Même correction sur Partie::getInitialesAttribute().
     */
    public function getInitialesAttribute($value): string
    {
        if ($value) return mb_strtoupper($value);

        return mb_strtoupper(
            collect(explode(' ', $this->name ?? ''))
                ->map(fn ($mot) => mb_substr($mot, 0, 1))
                ->filter()
                ->take(2)
                ->join('')
        );
    }

    // Pour l'API Inertia
    public function toInertiaArray(): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'email'      => $this->email,
            'roles'      => $this->roleValues(),
            'roleLabels' => $this->roleLabels(),
            'initiales'  => $this->initiales,
            'avatar'     => $this->avatar,
        ];
    }
}
