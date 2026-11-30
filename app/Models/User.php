<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $username
 * @property string $phone
 * @property Carbon|null $phone_verified_at
 * @property string|null $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string $status
 * @property string|null $status_reason
 * @property Carbon|null $last_login_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    protected $fillable = [
        'name',
        'username',
        'phone',
        'phone_verified_at',
        'email',
        'email_verified_at',
        'password',
        'status',
        'status_reason',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    protected $appends = [
        'avatar_url',
        'cover_url',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Public taste & bio profile.
     */
    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function getAvatarUrlAttribute(): ?string
    {
        if ($this->relationLoaded('profile') && $this->profile && ! empty($this->profile->avatar_url)) {
            return $this->profile->avatar_url;
        }

        if ($this->profile && ! empty($this->profile->avatar_url)) {
            return $this->profile->avatar_url;
        }

        $directPath = $this->avatar_path
            ?? $this->avatar
            ?? $this->profile_photo_path
            ?? $this->profile_photo_url
            ?? $this->image
            ?? null;

        if (! empty($directPath)) {
            return \App\Support\MediaUrl::resolve(null, $directPath);
        }

        return null;
    }

    public function getCoverUrlAttribute(): ?string
    {
        if ($this->relationLoaded('profile') && $this->profile && ! empty($this->profile->cover_url)) {
            return $this->profile->cover_url;
        }

        if ($this->profile && ! empty($this->profile->cover_url)) {
            return $this->profile->cover_url;
        }

        $directPath = $this->cover_image_path
            ?? $this->cover_path
            ?? $this->cover
            ?? null;

        if (! empty($directPath)) {
            return \App\Support\MediaUrl::resolve(null, $directPath);
        }

        return null;
    }

    /**
     * Seller merchant profile owned by this user.
     */
    public function seller(): HasOne
    {
        return $this->hasOne(Seller::class);
    }

    /**
     * Store memberships (team staff/managers).
     */
    public function sellerMemberships(): HasMany
    {
        return $this->hasMany(SellerMember::class);
    }

    public function isSeller(): bool
    {
        return $this->seller()->where('status', 'active')->exists();
    }


    /**
     * Saved delivery addresses.
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class);
    }

    /**
     * Curated product recommendations (My Picks).
     */
    public function picks(): HasMany
    {
        return $this->hasMany(UserPick::class);
    }

    /**
     * Products curated/picked by this user.
     */
    public function pickedProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'user_picks')
            ->withPivot(['caption', 'display_order', 'is_featured', 'is_public', 'recommendation_code'])
            ->withTimestamps();
    }

    /**
     * Personal community storefront.
     */
    public function communityShop(): HasOne
    {
        return $this->hasOne(CommunityShop::class);
    }

    /**
     * Product comments authored by user.
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ProductComment::class);
    }

    /**
     * Comment reactions submitted by user.
     */
    public function commentReactions(): HasMany
    {
        return $this->hasMany(CommentReaction::class);
    }

    /**
     * Append-only earnings ledger transactions.
     */
    public function earningsLedgers(): HasMany
    {
        return $this->hasMany(EarningsLedger::class);
    }

    /**
     * Payout withdrawal requests.
     */
    public function payoutRequests(): HasMany
    {
        return $this->hasMany(PayoutRequest::class);
    }

    /**
     * Other users who follow this user.
     */
    public function followers(): HasMany
    {
        return $this->hasMany(UserFollow::class, 'followed_user_id');
    }

    /**
     * Users that this user is following.
     */
    public function following(): HasMany
    {
        return $this->hasMany(UserFollow::class, 'follower_id');
    }

    public function isCommunitySeller(): bool
    {
        if ($this->relationLoaded('communityShop')) {
            return $this->communityShop && in_array($this->communityShop->status, ['active', 'verified']);
        }

        return $this->communityShop()->whereIn('status', ['active', 'verified'])->exists();
    }

    /**
     * User-role pivot associations.
     */
    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /**
     * Platform administrative/staff roles.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot('assigned_by_user_id')
            ->withTimestamps();
    }

    /**
     * Verification & recovery challenges.
     */
    public function authChallenges(): HasMany
    {
        return $this->hasMany(AuthChallenge::class);
    }

    /**
     * Audit logs authored by this user.
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_user_id');
    }

    /**
     * Role and status helper checks.
     */
    public function hasRole(string $roleName): bool
    {
        return $this->roles->contains('name', $roleName);
    }

    public function isAdmin(): bool
    {
        return $this->roles()->whereIn('name', Role::ADMIN_ROLES)->exists();
    }

    /** Any role other than the plain customer "user" role. */
    public function isStaff(): bool
    {
        return $this->roles()->where('name', '!=', Role::USER)->exists();
    }

    /** Give a newly registered account the customer "user" role (idempotent). */
    public function assignUserRole(): void
    {
        $this->roles()->syncWithoutDetaching([Role::userRole()->id]);
    }

    /** Accounts holding the customer "user" role — what registration reports count. */
    public function scopeWithUserRole($query)
    {
        return $query->whereHas('roles', fn ($q) => $q->where('name', Role::USER));
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the entity's in-app notifications.
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(AppNotification::class, 'notifiable')->latest();
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function isPhoneVerified(): bool
    {
        return $this->phone_verified_at !== null;
    }

    /**
     * Sent friendship requests / relationships.
     */
    public function sentFriendships(): HasMany
    {
        return $this->hasMany(Friendship::class, 'sender_id');
    }

    /**
     * Received friendship requests / relationships.
     */
    public function receivedFriendships(): HasMany
    {
        return $this->hasMany(Friendship::class, 'recipient_id');
    }

    /**
     * IDs of all confirmed friends.
     *
     * @return array<int>
     */
    public function friendIds(): array
    {
        $sent = $this->sentFriendships()
            ->where('status', 'accepted')
            ->pluck('recipient_id')
            ->all();

        $received = $this->receivedFriendships()
            ->where('status', 'accepted')
            ->pluck('sender_id')
            ->all();

        $candidateIds = array_values(array_unique(array_merge($sent, $received)));
        if ($candidateIds === []) return [];
        $blockedIds = Friendship::where('status', 'blocked')
            ->where(fn ($query) => $query->where('sender_id', $this->id)->orWhere('recipient_id', $this->id))
            ->get(['sender_id', 'recipient_id'])
            ->map(fn (Friendship $item) => $item->sender_id === $this->id ? $item->recipient_id : $item->sender_id)
            ->all();
        return static::query()->whereIn('id', $candidateIds)->whereNotIn('id', $blockedIds)
            ->where('status', 'active')->pluck('id')->all();
    }

    /**
     * Query builder for all confirmed friends.
     */
    public function friendsQuery()
    {
        $friendIds = $this->friendIds();

        return static::query()->whereIn('id', $friendIds);
    }

    /**
     * Find friendship record between this user and another.
     */
    public function friendshipWith(User|int $user): ?Friendship
    {
        $targetId = $user instanceof User ? $user->id : $user;

        return Friendship::where(function ($query) use ($targetId) {
            $query->where('sender_id', $this->id)->where('recipient_id', $targetId);
        })->orWhere(function ($query) use ($targetId) {
            $query->where('sender_id', $targetId)->where('recipient_id', $this->id);
        })->orderByRaw("CASE status WHEN 'blocked' THEN 0 WHEN 'accepted' THEN 1 WHEN 'pending' THEN 2 ELSE 3 END")
            ->orderByDesc('id')->first();
    }

    /**
     * Check if this user is confirmed friends with another.
     */
    public function isFriendsWith(User|int $user): bool
    {
        $targetId = $user instanceof User ? $user->id : $user;

        return in_array($targetId, $this->friendIds(), true);
    }

    /**
     * Determine relationship status with another user:
     * 'self' | 'friends' | 'pending_sent' | 'pending_received' | 'blocked' | 'none'
     */
    public function relationshipStatusWith(User|int $user): string
    {
        $targetId = $user instanceof User ? $user->id : $user;

        if ($this->id === $targetId) {
            return 'self';
        }

        $friendship = $this->friendshipWith($targetId);

        if (! $friendship) {
            return 'none';
        }

        if ($friendship->status === 'accepted') {
            return 'friends';
        }

        if ($friendship->status === 'blocked') {
            return 'blocked';
        }

        if ($friendship->status === 'pending') {
            return $friendship->sender_id === $this->id ? 'pending_sent' : 'pending_received';
        }

        return 'none';
    }

    /**
     * Calculate count of mutual friends with another user.
     */
    public function mutualFriendsCountWith(User|int $user): int
    {
        $target = $user instanceof User ? $user : static::find($user);
        if (! $target) {
            return 0;
        }

        $myFriends = $this->friendIds();
        $theirFriends = $target->friendIds();

        return count(array_intersect($myFriends, $theirFriends));
    }
}

