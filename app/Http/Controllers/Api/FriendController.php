<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommunityShop;
use App\Models\Friendship;
use App\Models\GroupBuyCampaign;
use App\Models\GroupBuyParticipant;
use App\Models\Order;
use App\Models\User;
use App\Models\UserPick;
use App\Services\EarningsService;
use App\Support\PickSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FriendController extends Controller
{
    public function __construct(
        protected ?EarningsService $earningsService = null
    ) {
        $this->earningsService = $earningsService ?? app(EarningsService::class);
    }
    private function perPage(Request $request, int $default = 20): int
    {
        return max(1, min((int) $request->input('per_page', $default), 50));
    }

    private function pageMeta(\Illuminate\Contracts\Pagination\LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ];
    }

    private function relatedIds(User $user, array $statuses): array
    {
        return Friendship::whereIn('status', $statuses)
            ->where(fn ($query) => $query->where('sender_id', $user->id)->orWhere('recipient_id', $user->id))
            ->get(['sender_id', 'recipient_id'])
            ->map(fn (Friendship $friendship) => $friendship->sender_id === $user->id ? $friendship->recipient_id : $friendship->sender_id)
            ->unique()->values()->all();
    }

    private function person(User $user, User $viewer): array
    {
        $avatar = $user->avatar_url ?? $user->profile?->avatar_url;
        $friendship = $viewer->friendshipWith($user);
        return [
            'id' => $user->id, 'name' => $user->name, 'username' => $user->username,
            'avatar_url' => $avatar, 'avatar' => $avatar,
            'locality' => $user->profile?->locality, 'bio' => $user->profile?->bio,
            'mutual_friends_count' => $viewer->mutualFriendsCountWith($user),
            'relationship_status' => $viewer->relationshipStatusWith($user),
            'friendship_id' => $friendship?->id,
        ];
    }

    /**
     * List confirmed friends of the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();
        $query = $currentUser->friendsQuery()->where('status', 'active')->with('profile');
        $friendsCount = (clone $query)->count();

        if ($search = $request->string('q')->trim()->value()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        $friends = $query->orderBy('name')->orderBy('id')->paginate($this->perPage($request, 20));

        $data = $friends->getCollection()->map(function (User $friend) use ($currentUser) {
            $avatar = $friend->avatar_url ?? $friend->profile?->avatar_url;

            return [
                'id' => $friend->id,
                'name' => $friend->name,
                'username' => $friend->username,
                'avatar_url' => $avatar,
                'avatar' => $avatar,
                'locality' => $friend->profile?->locality,
                'bio' => $friend->profile?->bio,
                'mutual_friends_count' => $currentUser->mutualFriendsCountWith($friend),
                'relationship_status' => 'friends',
                'friendship_id' => $currentUser->friendshipWith($friend)?->id,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'friends_count' => $friendsCount,
            'meta' => [
                'current_page' => $friends->currentPage(),
                'last_page' => $friends->lastPage(),
                'per_page' => $friends->perPage(),
                'total' => $friends->total(),
            ],
        ]);
    }

    /**
     * Get pending incoming and outgoing friend requests.
     */
    public function requests(Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();

        $hiddenIds = array_unique(array_merge($currentUser->friendIds(), $this->relatedIds($currentUser, ['blocked'])));
        $incomingQuery = Friendship::with('sender.profile')
            ->where('recipient_id', $currentUser->id)->where('status', 'pending')
            ->whereNotIn('sender_id', $hiddenIds)
            ->whereHas('sender', fn ($query) => $query->where('status', 'active'))
            ->latest('id');
        $outgoingQuery = Friendship::with('recipient.profile')
            ->where('sender_id', $currentUser->id)->where('status', 'pending')
            ->whereNotIn('recipient_id', $hiddenIds)
            ->whereHas('recipient', fn ($query) => $query->where('status', 'active'))
            ->latest('id');
        $incomingCount = (clone $incomingQuery)->count();
        $outgoingCount = (clone $outgoingQuery)->count();
        $paginated = $request->hasAny(['incoming_page', 'outgoing_page', 'per_page']);
        $perPage = $this->perPage($request);
        $incomingPage = $paginated ? $incomingQuery->paginate($perPage, ['*'], 'incoming_page', max(1, (int) $request->input('incoming_page', 1))) : null;
        $outgoingPage = $paginated ? $outgoingQuery->paginate($perPage, ['*'], 'outgoing_page', max(1, (int) $request->input('outgoing_page', 1))) : null;
        $incoming = ($incomingPage?->getCollection() ?? $incomingQuery->get())->map(fn (Friendship $item) => [
            'id' => $item->id, 'created_at' => $item->created_at?->toIso8601String(),
            'user' => $this->person($item->sender, $currentUser),
        ])->values();
        $outgoing = ($outgoingPage?->getCollection() ?? $outgoingQuery->get())->map(fn (Friendship $item) => [
            'id' => $item->id, 'created_at' => $item->created_at?->toIso8601String(),
            'user' => $this->person($item->recipient, $currentUser),
        ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'incoming' => $incoming,
                'outgoing' => $outgoing,
                'incoming_count' => $incomingCount,
                'outgoing_count' => $outgoingCount,
                'incoming_meta' => $incomingPage ? $this->pageMeta($incomingPage) : ['current_page' => 1, 'last_page' => 1, 'per_page' => max(1, $incomingCount), 'total' => $incomingCount],
                'outgoing_meta' => $outgoingPage ? $this->pageMeta($outgoingPage) : ['current_page' => 1, 'last_page' => 1, 'per_page' => max(1, $outgoingCount), 'total' => $outgoingCount],
            ],
        ]);
    }

    /**
     * Send a friend request by recipient_id or username.
     */
    public function sendRequest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipient_id' => ['nullable', 'integer', 'exists:users,id'],
            'username' => ['nullable', 'string', 'exists:users,username'],
        ]);

        if (empty($validated['recipient_id']) && empty($validated['username'])) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide either recipient_id or username.',
            ], 422);
        }

        /** @var User $currentUser */
        $currentUser = $request->user();

        /** @var User|null $recipient */
        $recipient = ! empty($validated['recipient_id'])
            ? User::find($validated['recipient_id'])
            : User::where('username', $validated['username'])->first();

        if (! $recipient || $recipient->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'User not found.'], 404);
        }

        if ($recipient->id === $currentUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot send a friend request to yourself.',
            ], 422);
        }

        return DB::transaction(function () use ($currentUser, $recipient) {
            // Lock the same ordered user pair for simultaneous reciprocal sends.
            // The existing directional unique key alone cannot prevent A→B and B→A.
            $people = User::whereIn('id', [$currentUser->id, $recipient->id])->orderBy('id')->lockForUpdate()->get();
            if ($people->count() !== 2 || $people->contains(fn (User $person) => $person->status !== 'active')) {
                return response()->json(['success' => false, 'message' => 'User not found.'], 404);
            }
            $relationships = Friendship::where(fn ($query) => $query->where('sender_id', $currentUser->id)->where('recipient_id', $recipient->id))
                ->orWhere(fn ($query) => $query->where('sender_id', $recipient->id)->where('recipient_id', $currentUser->id))
                ->lockForUpdate()->get();
            if ($relationships->contains('status', 'blocked')) {
                return response()->json(['success' => false, 'message' => 'Action unavailable.'], 403);
            }
            if ($existing = $relationships->firstWhere('status', 'accepted')) {
                return response()->json(['success' => true, 'message' => 'You are already friends.', 'relationship_status' => 'friends', 'friendship_id' => $existing->id, 'target_user_id' => $recipient->id]);
            }
            if ($existing = $relationships->firstWhere('status', 'pending')) {
                if ($existing->sender_id !== $currentUser->id) {
                    $existing->update(['status' => 'accepted', 'acted_at' => now()]);
                    return response()->json(['success' => true, 'message' => 'Accepted mutual friend request.', 'relationship_status' => 'friends', 'friendship_id' => $existing->id, 'target_user_id' => $recipient->id]);
                }
                return response()->json(['success' => true, 'message' => 'Friend request is already pending.', 'relationship_status' => 'pending_sent', 'friendship_id' => $existing->id, 'target_user_id' => $recipient->id]);
            }
            $friendship = $relationships->firstWhere('sender_id', $currentUser->id) ?? $relationships->first() ?? new Friendship();
            $friendship->fill(['sender_id' => $currentUser->id, 'recipient_id' => $recipient->id, 'status' => 'pending', 'acted_at' => null])->save();
            return response()->json(['success' => true, 'message' => 'Friend request sent successfully.', 'relationship_status' => 'pending_sent', 'friendship_id' => $friendship->id, 'target_user_id' => $recipient->id], 201);
        });
    }

    /**
     * Accept a pending incoming friend request.
     */
    public function acceptRequest(Request $request, int $id): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();

        $friendship = Friendship::where('id', $id)
            ->where('recipient_id', $currentUser->id)
            ->where('status', 'pending')
            ->whereNotIn('sender_id', $this->relatedIds($currentUser, ['blocked']))
            ->whereHas('sender', fn ($query) => $query->where('status', 'active'))
            ->first();

        if (! $friendship) {
            return response()->json([
                'success' => false,
                'message' => 'Friend request not found or already processed.',
            ], 404);
        }

        $changed = Friendship::where('id', $friendship->id)->where('recipient_id', $currentUser->id)->where('status', 'pending')->update([
            'status' => 'accepted',
            'acted_at' => now(),
        ]);
        if (! $changed) return response()->json(['success' => false, 'message' => 'This request was already processed.'], 409);

        return response()->json([
            'success' => true,
            'message' => 'Friend request accepted!',
            'relationship_status' => 'friends',
            'friendship_id' => $friendship->id,
            'target_user_id' => $friendship->sender_id,
        ]);
    }

    /**
     * Decline an incoming friend request.
     */
    public function declineRequest(Request $request, int $id): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();

        $friendship = Friendship::where('id', $id)
            ->where('recipient_id', $currentUser->id)
            ->where('status', 'pending')
            ->first();

        if (! $friendship) {
            return response()->json([
                'success' => false,
                'message' => 'Friend request not found.',
            ], 404);
        }

        $deleted = Friendship::where('id', $friendship->id)->where('recipient_id', $currentUser->id)->where('status', 'pending')->delete();
        if (! $deleted) return response()->json(['success' => false, 'message' => 'This request was already processed.'], 409);

        return response()->json([
            'success' => true,
            'message' => 'Friend request declined.',
            'relationship_status' => 'none',
            'target_user_id' => $friendship->sender_id,
        ]);
    }

    /**
     * Cancel an outgoing pending request.
     */
    public function cancelRequest(Request $request, int $id): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();

        $friendship = Friendship::where('id', $id)
            ->where('sender_id', $currentUser->id)
            ->where('status', 'pending')
            ->first();

        if (! $friendship) {
            return response()->json([
                'success' => false,
                'message' => 'Friend request not found.',
            ], 404);
        }

        $deleted = Friendship::where('id', $friendship->id)->where('sender_id', $currentUser->id)->where('status', 'pending')->delete();
        if (! $deleted) return response()->json(['success' => false, 'message' => 'This request was already processed.'], 409);

        return response()->json([
            'success' => true,
            'message' => 'Friend request cancelled.',
            'relationship_status' => 'none',
            'target_user_id' => $friendship->recipient_id,
        ]);
    }

    /**
     * Remove a confirmed friend.
     */
    public function unfriend(Request $request, int $userId): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();

        $friendship = $currentUser->friendshipWith($userId);

        if (! $friendship || $friendship->status !== 'accepted') {
            return response()->json([
                'success' => false,
                'message' => 'Friendship not found.',
            ], 404);
        }

        Friendship::where('status', 'accepted')
            ->where(fn ($query) => $query->where(fn ($pair) => $pair->where('sender_id', $currentUser->id)->where('recipient_id', $userId))
                ->orWhere(fn ($pair) => $pair->where('sender_id', $userId)->where('recipient_id', $currentUser->id)))
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Removed from friends.',
            'relationship_status' => 'none',
            'target_user_id' => $userId,
        ]);
    }

    /**
     * Search users by name, username, or phone number.
     */
    public function find(Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();
        $query = $request->string('q')->trim()->value();

        if (! $query || mb_strlen($query) < 2) {
            return response()->json([
                'success' => true,
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $this->perPage($request), 'total' => 0],
                'message' => 'Query must be at least 2 characters.',
            ]);
        }

        $page = User::with('profile')
            ->where('id', '!=', $currentUser->id)
            ->where('status', 'active')
            ->whereNotIn('id', $this->relatedIds($currentUser, ['blocked']))
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                    ->orWhere('username', 'like', "%{$query}%")
                    ->orWhere('phone', 'like', "%{$query}%");
            })
            ->orderBy('name')->orderBy('id')
            ->paginate($this->perPage($request));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (User $user) => $this->person($user, $currentUser))->values(),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /**
     * Get suggested users based on locality and mutual connections.
     */
    public function suggestions(Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $request->user();
        $excludedIds = array_merge([$currentUser->id], $this->relatedIds($currentUser, ['pending', 'accepted', 'blocked']));

        $suggestionsQuery = User::with('profile')
            ->whereNotIn('id', $excludedIds)
            ->where('status', 'active');

        // Public customer accounts have no staff role by default. Numeric role IDs
        // are installation-specific and must not hide newly registered people.
        $page = $suggestionsQuery->orderBy('name')->orderBy('id')->paginate($this->perPage($request, 15));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (User $user) => $this->person($user, $currentUser))->values(),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /**
     * Public / Authenticated Instagram-style user profile by username.
     */
    public function userProfile(Request $request, string $username): JsonResponse
    {
        /** @var User|null $currentUser */
        $currentUser = $request->user() ?? auth('sanctum')->user();

        /** @var User|null $user */
        $user = User::with('profile')->where('username', $username)->where('status', 'active')->first();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found.',
            ], 404);
        }

        $friendIds = $user->friendIds();
        $friendsCount = count($friendIds);

        $relationshipStatus = 'none';
        $mutualFriendsCount = 0;
        $friendshipId = null;

        if ($currentUser) {
            $relationshipStatus = $currentUser->relationshipStatusWith($user);
            if ($relationshipStatus === 'blocked') {
                return response()->json(['success' => false, 'message' => 'This user profile is not accessible.'], 403);
            }
            $mutualFriendsCount = $currentUser->mutualFriendsCountWith($user);
            $friendship = $currentUser->friendshipWith($user);
            $friendshipId = $friendship?->id;
        }

        $dropsJoinedCount = GroupBuyParticipant::where('user_id', $user->id)
            ->whereIn('status', ['reserved', 'confirmed'])
            ->distinct('campaign_id')
            ->count('campaign_id');
        $dropsOrganizedCount = GroupBuyCampaign::where('organizer_user_id', $user->id)->count();
        $followersCount = $user->followers()->count();
        $followingCount = $user->following()->count();

        // Active shop if exists with active listings
        $shop = CommunityShop::with(['activeListings' => function ($q) {
                $q->whereHas('product', fn ($product) => $product->publiclyAvailable())
                    ->orderBy('display_order', 'asc')->with(['product.primaryImage']);
            }])
            ->where('user_id', $user->id)
            ->whereIn('status', ['active', 'verified'])
            ->first();

        // User's public picks
        $picksPerPage = max(1, min((int) $request->input('picks_per_page', 12), 50));
        $publicPicks = UserPick::with(PickSummary::relations())
            ->where('user_id', $user->id)
            ->publiclyVisible()
            ->orderBy('is_featured', 'desc')
            ->orderBy('display_order', 'asc')
            ->orderBy('id', 'desc')
            ->paginate($picksPerPage, ['*'], 'picks_page', max(1, (int) $request->input('picks_page', 1)));
        $picksCount = $publicPicks->total();

        // Drops organized by this user with active participant count
        $organizedDrops = GroupBuyCampaign::with(['product.primaryImage', 'variant'])
            ->withCount(['participants' => function ($q) {
                $q->whereIn('status', ['reserved', 'confirmed']);
            }])
            ->where('organizer_user_id', $user->id)
            ->where('status', 'active')
            ->whereHas('product', fn ($product) => $product->publiclyAvailable())
            ->orderBy('id', 'desc')
            ->limit(6)
            ->get();

        $roles = $user->roles()->pluck('name')->all();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'phone_verified' => $user->isPhoneVerified(),
                'joined_at' => $user->created_at?->format('F Y'),
                'roles' => $roles,
                'is_seller' => $user->isSeller(),
                'is_community_seller' => $user->isCommunitySeller(),
                'profile' => [
                    'bio' => $user->profile?->bio,
                    'avatar_url' => $user->profile?->avatar_url,
                    'cover_url' => $user->profile?->cover_image_url,
                    'locality' => $user->profile?->locality,
                    'district' => $user->profile?->district,
                    'website_url' => $user->profile?->website_url,
                ],
                'stats' => [
                    'friends_count' => $friendsCount,
                    'mutual_friends_count' => $mutualFriendsCount,
                    'followers_count' => $followersCount,
                    'following_count' => $followingCount,
                    'picks_count' => $picksCount,
                    'drops_joined_count' => $dropsJoinedCount,
                    'drops_organized_count' => $dropsOrganizedCount,
                ],
                'relationship_status' => $relationshipStatus,
                'friendship_id' => $friendshipId,
                'shop' => $shop ? [
                    'id' => $shop->id,
                    'name' => $shop->name,
                    'slug' => $shop->slug,
                    'description' => $shop->description,
                    'logo_url' => $shop->logo_url,
                    'banner_url' => $shop->banner_url,
                    'is_verified' => (bool) $shop->is_verified,
                    'status' => $shop->status,
                    'listings_count' => $shop->activeListings->count(),
                    'listings' => $shop->activeListings->take(8)->map(function ($l) {
                        return [
                            'id' => $l->id,
                            'caption' => $l->caption,
                            'selling_price' => (float) $l->selling_price,
                            'product' => [
                                'id' => $l->product->id,
                                'title' => $l->product->title,
                                'slug' => $l->product->slug,
                                'base_price' => (float) $l->product->base_price,
                                'image' => $l->product->primaryImage?->image_url ?? $l->product->image,
                                'brand' => $l->product->brand,
                            ],
                        ];
                    })->values()->all(),
                ] : null,
                'picks' => $publicPicks->getCollection()->map(fn (UserPick $pick) => PickSummary::make($pick))->values()->all(),
                'picks_meta' => [
                    'current_page' => $publicPicks->currentPage(),
                    'last_page' => $publicPicks->lastPage(),
                    'per_page' => $publicPicks->perPage(),
                    'total' => $publicPicks->total(),
                ],
                'drops' => $organizedDrops->map(function ($drop) {
                    return [
                        'id' => $drop->id,
                        'campaign_code' => $drop->campaign_code,
                        'title' => $drop->title,
                        'group_price' => (float) $drop->group_price,
                        'target_participants' => (int) $drop->target_participants,
                        'max_participants' => (int) $drop->max_participants,
                        'participants_count' => (int) ($drop->participants_count ?? 0),
                        'start_at' => $drop->start_at?->toIso8601String(),
                        'end_at' => $drop->end_at?->toIso8601String(),
                        'product' => $drop->product ? [
                            'id' => $drop->product->id,
                            'title' => $drop->product->title,
                            'slug' => $drop->product->slug,
                            'base_price' => (float) $drop->product->base_price,
                            'image' => $drop->product->primaryImage?->thumbnail_url ?? $drop->product->primaryImage?->image_url ?? $drop->product->image,
                        ] : null,
                    ];
                })->values()->all(),
            ],
        ]);
    }

    /**
     * Get authenticated user's profile summary with real database stats and balances.
     */
    public function summary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->fresh(['profile']) ?? $request->user();

        $friendIds = $user->friendIds();
        $friendsCount = count($friendIds);
        $followersCount = $user->followers()->count();
        $followingCount = $user->following()->count();
        $picksCount = UserPick::where('user_id', $user->id)->count();
        $dropsJoinedCount = GroupBuyParticipant::where('user_id', $user->id)
            ->whereIn('status', ['reserved', 'confirmed'])
            ->distinct('campaign_id')
            ->count('campaign_id');
        $dropsOrganizedCount = GroupBuyCampaign::where('organizer_user_id', $user->id)->count();
        $ordersCount = Order::where('user_id', $user->id)->count();

        $shop = CommunityShop::where('user_id', $user->id)->first();
        $balances = $this->earningsService->getUserBalances($user);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'phone' => $user->phone,
                    'phone_verified' => $user->isPhoneVerified(),
                    'avatar_url' => $user->profile?->avatar_url,
                    'cover_url' => $user->profile?->cover_image_url,
                    'bio' => $user->profile?->bio,
                    'locality' => $user->profile?->locality ?? 'Jashore',
                    'district' => $user->profile?->district ?? 'Jashore',
                    'joined_at' => $user->created_at?->format('F Y'),
                ],
                'stats' => [
                    'friends_count' => $friendsCount,
                    'followers_count' => $followersCount,
                    'following_count' => $followingCount,
                    'picks_count' => $picksCount,
                    'drops_joined_count' => $dropsJoinedCount,
                    'drops_organized_count' => $dropsOrganizedCount,
                    'orders_count' => $ordersCount,
                ],
                'balances' => $balances,
                'shop' => $shop,
                'has_shop' => (bool) $shop,
            ],
        ]);
    }
}
