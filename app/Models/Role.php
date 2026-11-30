<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    use HasFactory;

    /** Role every self-registered customer account gets. Matched by name, never by id. */
    public const USER = 'user';

    public const ADMIN_ROLES = ['admin', 'super_admin'];

    protected $fillable = [
        'name',
        'display_name',
        'description',
    ];

    public static function userRole(): self
    {
        return static::firstOrCreate(
            ['name' => self::USER],
            ['display_name' => 'User', 'description' => 'Registered customer account']
        );
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_roles')
            ->withPivot('assigned_by_user_id')
            ->withTimestamps();
    }
}
