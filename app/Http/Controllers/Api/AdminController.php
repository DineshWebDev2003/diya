<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Faq;
use App\Models\SuccessStory;
use App\Models\BlogPost;
use App\Models\Plan;
use App\Models\FamilyDetail;
use App\Models\PartnerPreference;
use App\Models\Religion;
use App\Models\Caste;
use App\Models\State;
use App\Models\City;
use App\Models\BloodGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\MemberResource;
use App\Services\StaffPerformanceService;
use App\Services\MemberUserService;

class AdminController extends Controller
{
    public function __construct(
        private StaffPerformanceService $staffPerformance,
        private MemberUserService $memberUserService,
    ) {}

    public function profile(Request $request)
    {
        $user = $request->user();
        return response()->json([
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'gender' => $user->gender,
            'dob' => $user->dob?->format('Y-m-d'),
            'role' => $user->role,
            'photo' => $user->photo,
            'createdAt' => $user->created_at?->format('Y-m-d'),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $user->id,
            'phone' => 'sometimes|nullable|string|max:20',
            'gender' => 'sometimes|nullable|string',
            'dob' => 'sometimes|nullable|date',
        ]);
        $user->update($data);
        return response()->json(['message' => 'Profile updated successfully']);
    }

    public function uploadProfilePhoto(Request $request)
    {
        $request->validate(['photo' => 'required|image|max:5120']);
        $path = $request->file('photo')->store('admin-photos', 'public');
        $user = $request->user();
        $user->photo = asset('storage/' . $path);
        $user->save();
        return response()->json(['url' => $user->photo]);
    }

    public function dashboard()
    {
        $totalUsers = User::where('role', 'member')->count();
        $premiumUsers = User::where('role', 'member')->whereHas('profile', fn($q) => $q->where('premium', true))->count();

        return response()->json([
            'stats' => [
                'totalUsers' => $totalUsers,
                'activeUsers' => User::where('role', 'member')->where('updated_at', '>=', now()->subDays(30))->count(),
                'premiumUsers' => $premiumUsers,
                'revenue' => Payment::where('status', 'paid')->sum('amount'),
                'newSignups' => User::where('role', 'member')->whereDate('created_at', today())->count(),
                'matches' => \App\Models\Interest::count() ?: \App\Models\SuccessStory::count(),
            ],
            'revenueChart' => [
                ['month' => 'Jan', 'revenue' => 820000, 'signups' => 240],
                ['month' => 'Feb', 'revenue' => 940000, 'signups' => 280],
                ['month' => 'Mar', 'revenue' => 1120000, 'signups' => 320],
                ['month' => 'Apr', 'revenue' => 1080000, 'signups' => 305],
                ['month' => 'May', 'revenue' => 1245000, 'signups' => 360],
                ['month' => 'Jun', 'revenue' => 1390000, 'signups' => 412],
            ],
            'recentLeads' => Lead::with('assignedStaff')->latest()->take(6)->get(),
        ]);
    }

    public function users(Request $request)
    {
        $query = User::where('role', 'member')->with('profile.gallery', 'profile.familyDetail', 'profile.partnerPreference', 'activeSubscription.plan');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhereHas('profile', fn($p) => $p->where('display_id', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('has_photo')) {
            if ($request->has_photo === 'yes') {
                $query->whereHas('profile', fn($p) => $p->whereNotNull('photo')->where('photo', '!=', ''));
            } elseif ($request->has_photo === 'no') {
                $query->where(function ($q) {
                    $q->whereDoesntHave('profile')
                        ->orWhereHas('profile', function ($p) {
                            $p->where(function ($inner) {
                                $inner->whereNull('photo')->orWhere('photo', '');
                            });
                        });
                });
            }
        }

        if ($request->filled('has_gallery')) {
            if ($request->has_gallery === 'yes') {
                $query->where(function ($q) {
                    $q->whereHas('profile.gallery')
                      ->orWhereHas('profile', fn($p) => $p->whereNotNull('photo')->where('photo', '!=', ''));
                });
            } elseif ($request->has_gallery === 'no') {
                $query->where(function ($q) {
                    $q->whereDoesntHave('profile')
                        ->orWhereHas('profile', function ($p) {
                            $p->whereDoesntHave('gallery')
                               ->where(function ($inner) {
                                   $inner->whereNull('photo')->orWhere('photo', '');
                               });
                        });
                });
            }
        }

        if ($request->filled('premium')) {
            if ($request->premium === 'yes') {
                $query->whereHas('profile', fn($p) => $p->where('premium', true));
            } elseif ($request->premium === 'no') {
                $query->where(function ($q) {
                    $q->whereDoesntHave('profile')
                        ->orWhereHas('profile', fn($p) => $p->where('premium', false));
                });
            }
        }

        if ($request->filled('featured')) {
            if ($request->featured === 'yes') {
                $query->whereHas('profile', fn($p) => $p->where('featured', true));
            } elseif ($request->featured === 'no') {
                $query->where(function ($q) {
                    $q->whereDoesntHave('profile')
                        ->orWhereHas('profile', fn($p) => $p->where('featured', false));
                });
            }
        }

        $baseCountQuery = clone $query;

        if ($request->filled('gender') && $request->gender !== 'all') {
            $query->where('gender', $request->gender);
        }

        $additional = [
            'counts' => [
                'all' => (clone $baseCountQuery)->count(),
                'male' => (clone $baseCountQuery)->where('gender', 'male')->count(),
                'female' => (clone $baseCountQuery)->where('gender', 'female')->count(),
                'premium' => (clone $baseCountQuery)->whereHas('profile', fn($p) => $p->where('premium', true))->count(),
                'premium_male' => (clone $baseCountQuery)->where('gender', 'male')->whereHas('profile', fn($p) => $p->where('premium', true))->count(),
                'premium_female' => (clone $baseCountQuery)->where('gender', 'female')->whereHas('profile', fn($p) => $p->where('premium', true))->count(),
            ]
        ];

        if ($request->boolean('all')) {
            return MemberResource::collection($query->latest()->get())->additional($additional);
        }

        return MemberResource::collection($query->latest()->paginate(20))->additional($additional);
    }

    private function resolveUserByIdOrDisplay(string|int $id, bool $memberOnly = false): User
    {
        $raw = (string) $id;
        $query = User::query();
        if ($memberOnly) {
            $query->where('role', 'member');
        }

        $query->where(function ($q) use ($raw) {
            if (is_numeric($raw)) {
                $q->where('id', (int) $raw);
            }
            $q->orWhereHas('profile', fn ($p) => $p->where('display_id', $raw));
            if (preg_match('/^(?:DM|UK)00(\d{4,})$/', $raw, $m)) {
                $userIdFromDisplay = (int) $m[1] - 10000;
                if ($userIdFromDisplay > 0) {
                    $q->orWhere('id', $userIdFromDisplay);
                }
            }
        });

        return $query->firstOrFail();
    }

    public function updateUser(Request $request, $id)
    {
        $user = $this->resolveUserByIdOrDisplay($id);
        $actor = $request->user();
        $isAdmin = $actor->role === 'admin' || $actor->hasRole('admin') || $actor->hasRole('super-admin');

        if (($user->role === 'admin' || $user->hasRole('admin') || $user->hasRole('super-admin')) && !$isAdmin) {
            return response()->json(['message' => 'Only administrators can modify admin accounts.'], 403);
        }

        $profile = $user->profile()->firstOrCreate(
            [],
            ['display_id' => 'DM-' . str_pad((string) $user->id, 5, '0', STR_PAD_LEFT)]
        );

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|nullable|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'gender' => 'sometimes|required|in:male,female,other',
            'role' => 'sometimes|nullable|string|max:50',
            'password' => 'sometimes|nullable|string|min:8',
            'dob' => 'sometimes|nullable|date',
            'bio' => 'sometimes|nullable|string|max:1000',
            'smoking_status' => 'sometimes|nullable|in:yes,no',
            'drinking_status' => 'sometimes|nullable|in:yes,no',
            'disability' => 'sometimes|nullable|in:yes,no',
            'height' => 'sometimes|nullable|string',
            'blood_group' => 'sometimes|nullable|string|max:20',
            'skin_colour' => 'sometimes|nullable|string|max:50',
            'religion' => 'sometimes|nullable|string',
            'community' => 'sometimes|nullable|string',
            'mother_tongue' => 'sometimes|nullable|string',
            'motherTongue' => 'sometimes|nullable|string',
            'profile_for' => 'sometimes|nullable|string|max:50',
            'city' => 'sometimes|nullable|string',
            'state' => 'sometimes|nullable|string',
            'profession' => 'sometimes|nullable|string',
            'education' => 'sometimes|nullable|string',
            'income' => 'sometimes|nullable|string',
            'marital_status' => 'sometimes|nullable|string',
            'maritalStatus' => 'sometimes|nullable|string',
            'premium' => 'sometimes|boolean',
            'verified' => 'sometimes|boolean',
            'featured' => 'sometimes|boolean',
            'plan_id' => 'sometimes|nullable|integer',
            'planId' => 'sometimes|nullable|integer',
            'photo' => 'sometimes|nullable|string|max:2048',
            'gallery' => 'sometimes|array',
            'gallery.*' => 'string|max:2048',
            'family' => 'sometimes|array',
            'family.father' => 'sometimes|nullable|string|max:255',
            'family.mother' => 'sometimes|nullable|string|max:255',
            'family.siblings' => 'sometimes|nullable|string|max:500',
            'family.familyType' => 'sometimes|nullable|string|max:100',
            'family.familyStatus' => 'sometimes|nullable|string|max:100',
            'partnerPrefs' => 'sometimes|array',
            'partnerPrefs.ageRange' => 'sometimes|nullable|string|max:50',
            'partnerPrefs.heightRange' => 'sometimes|nullable|string|max:50',
            'partnerPrefs.religion' => 'sometimes|nullable|string|max:100',
            'partnerPrefs.community' => 'sometimes|nullable|string|max:100',
            'partnerPrefs.education' => 'sometimes|nullable|string|max:100',
            'partnerPrefs.profession' => 'sometimes|nullable|string|max:100',
            'partnerPrefs.location' => 'sometimes|nullable|string|max:100',
        ]);

        $userData = collect($data)->only(['name', 'email', 'phone', 'gender', 'dob'])->toArray();
        if (!empty($data['password'])) {
            $userData['password'] = Hash::make($data['password']);
        }
        if (!empty($data['role'])) {
            $requestedRole = $data['role'];
            if (in_array(strtolower($requestedRole), ['admin', 'super-admin'], true) && !$isAdmin) {
                return response()->json(['message' => 'Only administrators can assign admin roles.'], 403);
            }
            if (in_array($requestedRole, ['member', 'staff', 'manager', 'admin'], true)) {
                $userData['role'] = $requestedRole;
            } else {
                $userData['role'] = 'staff';
            }
            if (\Spatie\Permission\Models\Role::where('name', $requestedRole)->where('guard_name', 'web')->exists()) {
                $user->syncRoles([$requestedRole]);
            }
        }
        if (count($userData) > 0) {
            $user->update($userData);
        }

        if (array_key_exists('dob', $data) && $data['dob'] && $profile) {
            $profile->update(['age' => \Carbon\Carbon::parse($data['dob'])->age]);
        }

        $profileData = [];
        $mappings = [
            'motherTongue' => 'mother_tongue',
            'maritalStatus' => 'marital_status',
        ];
        foreach (['bio', 'height', 'blood_group', 'skin_colour', 'religion', 'community', 'city', 'state', 'profession', 'education', 'income', 'premium', 'verified', 'featured', 'photo', 'smoking_status', 'drinking_status', 'disability', 'profile_for'] as $field) {
            if (array_key_exists($field, $data)) {
                $profileData[$field] = $data[$field];
            }
        }
        foreach ($mappings as $camel => $snake) {
            if (array_key_exists($camel, $data)) {
                $profileData[$snake] = $data[$camel];
            } elseif (array_key_exists($snake, $data)) {
                $profileData[$snake] = $data[$snake];
            }
        }

        if ($profile && count($profileData) > 0) {
            $profile->update($profileData);
        }

        // Handle family details
        if ($profile && isset($data['family'])) {
            $familyData = [];
            if (array_key_exists('father', $data['family'])) $familyData['father'] = $data['family']['father'];
            if (array_key_exists('mother', $data['family'])) $familyData['mother'] = $data['family']['mother'];
            if (array_key_exists('siblings', $data['family'])) $familyData['siblings'] = $data['family']['siblings'];
            if (array_key_exists('familyType', $data['family'])) $familyData['family_type'] = $data['family']['familyType'];
            if (array_key_exists('familyStatus', $data['family'])) $familyData['family_status'] = $data['family']['familyStatus'];
            if (count($familyData) > 0) {
                $profile->familyDetail()->updateOrCreate([], $familyData);
            }
        }

        // Handle partner preferences
        if ($profile && isset($data['partnerPrefs'])) {
            $prefData = [];
            if (array_key_exists('ageRange', $data['partnerPrefs'])) $prefData['age_range'] = $data['partnerPrefs']['ageRange'];
            if (array_key_exists('heightRange', $data['partnerPrefs'])) $prefData['height_range'] = $data['partnerPrefs']['heightRange'];
            if (array_key_exists('religion', $data['partnerPrefs'])) $prefData['religion'] = $data['partnerPrefs']['religion'];
            if (array_key_exists('community', $data['partnerPrefs'])) $prefData['community'] = $data['partnerPrefs']['community'];
            if (array_key_exists('education', $data['partnerPrefs'])) $prefData['education'] = $data['partnerPrefs']['education'];
            if (array_key_exists('profession', $data['partnerPrefs'])) $prefData['profession'] = $data['partnerPrefs']['profession'];
            if (array_key_exists('location', $data['partnerPrefs'])) $prefData['location'] = $data['partnerPrefs']['location'];
            if (count($prefData) > 0) {
                $profile->partnerPreference()->updateOrCreate([], $prefData);
            }
        }

        // Handle Plan ID updates
        $planIdField = null;
        if (array_key_exists('planId', $data)) {
            $planIdField = $data['planId'];
        } elseif (array_key_exists('plan_id', $data)) {
            $planIdField = $data['plan_id'];
        }

        if ($planIdField !== null || array_key_exists('planId', $data) || array_key_exists('plan_id', $data)) {
            if (empty($planIdField)) {
                // Degrade to Free
                if ($profile) {
                    $profile->update(['premium' => false]);
                }
                $user->subscriptions()->where('status', 'active')->update(['status' => 'expired']);
            } else {
                $plan = Plan::findOrFail($planIdField);
                if ($profile) {
                    $profile->update(['premium' => true]);
                }
                // Add plan quotas to the user
                $user->contact_quota = ($user->contact_quota === -1 || ($plan->contact_quota ?? 0) === -1)
                    ? -1
                    : ($user->contact_quota + ($plan->contact_quota ?? 0));
                $user->message_quota = ($user->message_quota === -1 || ($plan->message_quota ?? 0) === -1)
                    ? -1
                    : ($user->message_quota + ($plan->message_quota ?? 0));
                $user->credits = ($user->credits === -1 || ($plan->credits ?? 0) === -1)
                    ? -1
                    : ($user->credits + ($plan->credits ?? 0));
                $user->save();
                $user->subscriptions()->where('status', 'active')->where('plan_id', '!=', $planIdField)->update(['status' => 'expired']);
                $sub = $user->subscriptions()->where('status', 'active')->where('plan_id', $planIdField)->first();
                if (!$sub) {
                    \App\Models\Subscription::create([
                        'user_id' => $user->id,
                        'plan_id' => $planIdField,
                        'starts_at' => now(),
                        'ends_at' => $plan->computeEndsAt(),
                        'status' => 'active',
                    ]);
                }
            }
        }

        if ($profile && isset($data['gallery'])) {
            // Delete old gallery records
            $profile->gallery()->delete();
            // Re-create new gallery records
            foreach ($data['gallery'] as $index => $imageUrl) {
                if ($imageUrl) {
                    \App\Models\ProfileGallery::create([
                        'member_profile_id' => $profile->id,
                        'image_url' => $imageUrl,
                        'sort_order' => $index,
                    ]);
                }
            }
        }

        return response()->json([
            'message' => 'User updated successfully',
            'user' => new MemberResource($user->fresh())
        ]);
    }

    public function deleteUser($id)
    {
        $user = $this->resolveUserByIdOrDisplay($id, true);
        \Illuminate\Support\Facades\DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->delete();
        });
        return response()->json(['message' => 'User deleted successfully']);
    }

    public function bulkDeleteUsers(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id',
        ]);

        User::where('role', 'member')->whereIn('id', $request->ids)->delete();

        return response()->json(['message' => 'Selected users deleted successfully']);
    }

    public function bulkPremiumUsers(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id',
            'premium' => 'required|boolean',
            'plan_id' => 'nullable|exists:plans,id',
        ]);

        \App\Models\MemberProfile::whereIn('user_id', $request->ids)->update([
            'premium' => $request->premium
        ]);

        if ($request->premium && $request->filled('plan_id')) {
            $plan = \App\Models\Plan::find($request->plan_id);
            foreach ($request->ids as $userId) {
                $user = User::find($userId);
                if ($user && $plan) {
                    // Update user stats according to plan allowances
                    $user->update([
                        'credits' => ($user->credits === -1 || ($plan->credits ?? 0) === -1) ? -1 : ($user->credits + ($plan->credits ?? 0)),
                        'contact_quota' => ($user->contact_quota === -1 || ($plan->contact_quota ?? 0) === -1) ? -1 : ($user->contact_quota + ($plan->contact_quota ?? 0)),
                        'message_quota' => ($user->message_quota === -1 || ($plan->message_quota ?? 0) === -1) ? -1 : ($user->message_quota + ($plan->message_quota ?? 0)),
                    ]);

                    // Add subscription record
                    \App\Models\Subscription::create([
                        'user_id' => $user->id,
                        'plan_id' => $plan->id,
                        'starts_at' => now(),
                        'ends_at' => $plan->computeEndsAt(),
                        'status' => 'active',
                    ]);
                }
            }
        }

        return response()->json(['message' => 'Selected users premium status and membership plan updated successfully']);
    }

    private function activateUserPlan(User $user, Plan $plan): void
    {
        \App\Models\MemberProfile::updateOrCreate(
            ['user_id' => $user->id],
            ['premium' => true]
        );

        $user->update([
            'credits' => ($user->credits === -1 || ($plan->credits ?? 0) === -1) ? -1 : (($user->credits ?? 0) + ($plan->credits ?? 0)),
            'contact_quota' => ($user->contact_quota === -1 || ($plan->contact_quota ?? 0) === -1) ? -1 : (($user->contact_quota ?? 0) + ($plan->contact_quota ?? 0)),
            'message_quota' => ($user->message_quota === -1 || ($plan->message_quota ?? 0) === -1) ? -1 : (($user->message_quota ?? 0) + ($plan->message_quota ?? 0)),
        ]);

        \App\Models\Subscription::where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'replaced']);

        \App\Models\Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'starts_at' => now(),
            'ends_at' => $plan->computeEndsAt(),
            'status' => 'active',
        ]);

        \App\Models\Notification::create([
            'user_id' => $user->id,
            'type' => 'plan_activated',
            'title' => 'Premium Plan Activated',
            'message' => "Your {$plan->name} membership plan is now active!",
        ]);
    }

    public function planRequests(Request $request)
    {
        $leads = Lead::where('source', 'Plan Request')
            ->with(['assignedStaff:id,name', 'notes' => fn($q) => $q->with('author:id,name')->latest()])
            ->latest()
            ->get();

        $userIds = $leads->pluck('created_by')->filter()->unique()->values();
        $users = User::whereIn('id', $userIds)
            ->with(['profile', 'activeSubscription.plan'])
            ->get()
            ->keyBy('id');

        $plans = Plan::where('is_active', true)->orderBy('price')->get();
        $staffList = User::where('role', 'staff')->orderBy('name')->get(['id', 'name']);

        $items = $leads->map(function ($lead) use ($users, $plans) {
            $user = $lead->created_by ? $users->get($lead->created_by) : null;
            if (!$user && $lead->email) {
                $user = User::where('email', $lead->email)->with(['profile', 'activeSubscription.plan'])->first();
            }
            $latestNoteObj = $lead->notes->first();
            $latestNote = $latestNoteObj?->note ?? '';
            $requestedPlanName = null;
            if (preg_match('/Requested\s+(.+?)\s*\(Rs/i', $latestNote, $m)) {
                $requestedPlanName = trim($m[1]);
            }
            $matchedPlan = $requestedPlanName
                ? $plans->first(fn($p) => strcasecmp($p->name, $requestedPlanName) === 0)
                : null;

            return [
                'id' => $lead->id,
                'display_id' => $lead->display_id,
                'name' => $lead->name,
                'phone' => $lead->phone,
                'email' => $lead->email,
                'status' => $lead->status,
                'note' => $latestNote,
                'assigned_to' => $lead->assigned_to,
                'assigned_staff_name' => $lead->assignedStaff?->name,
                'follow_up_at' => $latestNoteObj?->follow_up_at?->toIso8601String(),
                'remarks' => $lead->notes->take(5)->map(fn($n) => [
                    'id' => $n->id,
                    'note' => $n->note,
                    'author' => $n->author?->name ?? 'System',
                    'follow_up_at' => $n->follow_up_at?->toIso8601String(),
                    'status' => $n->status,
                    'created_at' => $n->created_at?->toIso8601String(),
                ])->values(),
                'requested_plan_name' => $requestedPlanName,
                'requested_plan_id' => $matchedPlan?->id,
                'user_id' => $user?->id,
                'profile_id' => $user?->profile?->display_id ?? ($user ? '#' . $user->id : null),
                'is_premium' => (bool) ($user?->profile?->premium ?? false),
                'active_plan' => $user?->activeSubscription?->plan?->name,
                'created_at' => $lead->created_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'requests' => $items,
            'plans' => $plans,
            'staff' => $staffList,
        ]);
    }

    public function activatePlanRequest(Request $request, $leadId)
    {
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:plans,id',
        ]);

        $lead = Lead::findOrFail($leadId);
        $plan = Plan::findOrFail($data['plan_id']);

        $user = $lead->created_by
            ? User::find($lead->created_by)
            : User::where('email', $lead->email)->first();

        if (!$user) {
            return response()->json(['message' => 'Associated member user not found.'], 404);
        }

        $this->activateUserPlan($user, $plan);
        $lead->update(['status' => 'Converted']);

        return response()->json([
            'message' => "{$user->name} upgraded to {$plan->name} (Premium).",
        ]);
    }

    public function assignPlan(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'plan_id' => 'required|integer|exists:plans,id',
        ]);

        $user = User::findOrFail($data['user_id']);
        $plan = Plan::findOrFail($data['plan_id']);

        $this->activateUserPlan($user, $plan);

        Lead::where('source', 'Plan Request')
            ->where('created_by', $user->id)
            ->where('status', '!=', 'Converted')
            ->update(['status' => 'Converted']);

        return response()->json([
            'message' => "Assigned {$plan->name} to {$user->name} and enabled Premium.",
        ]);
    }

    public function memberLookup(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $query = User::where('role', 'member')->with(['profile', 'activeSubscription.plan']);

        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhereHas('profile', fn($p) => $p->where('display_id', 'like', "%{$q}%"));
            });
        }

        $members = $query->latest()->limit(25)->get()->map(fn($u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'display_id' => $u->profile?->display_id ?? ('#' . $u->id),
            'premium' => (bool) ($u->profile?->premium ?? false),
            'active_plan' => $u->activeSubscription?->plan?->name,
        ]);

        return response()->json($members);
    }

    public function bulkVerifyUsers(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:users,id',
            'verified' => 'required|boolean',
        ]);

        \App\Models\MemberProfile::whereIn('user_id', $request->ids)->update([
            'verified' => $request->verified
        ]);

        return response()->json(['message' => 'Selected users verification status updated successfully']);
    }

    public function changePassword(Request $request, $id)
    {
        $user = $this->resolveUserByIdOrDisplay($id, true);

        $data = $request->validate([
            'password' => 'required|string|min:8',
        ]);

        $user->update(['password' => Hash::make($data['password'])]);

        return response()->json(['message' => 'Password changed successfully']);
    }

    public function changePasswordSelf(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required_without:password|string|min:8|confirmed|different:current_password',
            'password' => 'required_without:new_password|string|min:8|different:current_password',
        ]);

        $user = $request->user();
        $lockKey = 'pwd-change-fail:' . $user->id . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($lockKey, 5)) {
            $seconds = RateLimiter::availableIn($lockKey);
            return response()->json([
                'message' => "Too many incorrect password attempts. Please try again in {$seconds} seconds.",
            ], 429);
        }

        if (!Hash::check($data['current_password'], $user->password)) {
            RateLimiter::hit($lockKey, 900);
            $remaining = max(0, 5 - RateLimiter::attempts($lockKey));
            return response()->json([
                'message' => $remaining > 0
                    ? "Current password is incorrect. {$remaining} attempt(s) remaining."
                    : 'Too many incorrect password attempts. Locked for 15 minutes.',
            ], $remaining > 0 ? 422 : 429);
        }

        RateLimiter::clear($lockKey);
        $newPwd = $data['new_password'] ?? $data['password'];
        $user->update(['password' => Hash::make($newPwd)]);

        $currentTokenId = $user->currentAccessToken()?->id;
        if ($currentTokenId) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return response()->json(['message' => 'Password changed successfully']);
    }

    public function createUser(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'required|string|max:20',
            'gender' => 'required|in:male,female,other',
            'password' => 'required|string|min:8',
            'role' => 'nullable|string|max:50',
            'dob' => 'nullable|date',
            'religion_id' => 'nullable|integer|exists:religions,id',
            'religion' => 'nullable|string|max:100',
            'caste_id' => 'nullable|integer|exists:castes,id',
            'community' => 'nullable|string|max:100',
            'state_id' => 'nullable|integer|exists:states,id',
            'state' => 'nullable|string|max:100',
            'city_id' => 'nullable|integer|exists:cities,id',
            'city' => 'nullable|string|max:100',
            'mother_tongue' => 'nullable|string|max:50',
            'profile_for' => 'nullable|string|max:50',
            'bio' => 'nullable|string|max:1000',
            'height' => 'nullable|string|max:50',
            'marital_status' => 'nullable|string|max:50',
            'blood_group' => 'nullable|string|max:20',
            'skin_colour' => 'nullable|string|max:50',
            'smoking_status' => 'nullable|in:yes,no',
            'drinking_status' => 'nullable|in:yes,no',
            'disability' => 'nullable|in:yes,no',
            'education' => 'nullable|string|max:255',
            'profession' => 'nullable|string|max:255',
            'income' => 'nullable|string|max:100',
            'photo' => 'nullable|string|max:2048',
            'premium' => 'nullable|boolean',
            'verified' => 'nullable|boolean',
            'featured' => 'nullable|boolean',
            'plan_id' => 'nullable|integer|exists:plans,id',
            'family' => 'nullable|array',
            'partnerPrefs' => 'nullable|array',
        ]);

        $data['religion'] = $data['religion'] ?? 'Other';
        $data['community'] = $data['community'] ?? 'General';
        $data['state'] = $data['state'] ?? 'Tamil Nadu';
        $data['city'] = $data['city'] ?? 'Chennai';

        $requestedRole = $data['role'] ?? 'member';
        $actor = $request->user();
        $isAdmin = $actor->role === 'admin' || $actor->hasRole('admin') || $actor->hasRole('super-admin');
        if (in_array(strtolower($requestedRole), ['admin', 'super-admin'], true) && !$isAdmin) {
            return response()->json(['message' => 'Only administrators can create admin accounts.'], 403);
        }
        $user = $this->memberUserService->create($data);

        if ($requestedRole && $requestedRole !== 'member') {
            $user->update([
                'role' => in_array($requestedRole, ['staff', 'manager', 'admin'], true) ? $requestedRole : 'staff',
            ]);
            if (\Spatie\Permission\Models\Role::where('name', $requestedRole)->where('guard_name', 'web')->exists()) {
                $user->syncRoles([$requestedRole]);
            }
        }

        return response()->json([
            'message' => 'User created successfully',
            'user' => new MemberResource($user->fresh()),
        ], 201);
    }

    public function uploadFile(Request $request)
    {
        $request->validate([
            'image' => 'required|image|max:5120',
            'type' => 'nullable|string|in:profile,gallery',
        ]);

        $type = $request->input('type', 'profile');
        $folder = $type === 'gallery' ? 'gallery' : 'photos';

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            $maxWidth = 1000;
            $webpQuality = 82;

            if (function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
                $contents = file_get_contents($file->getRealPath());
                $src = @imagecreatefromstring($contents);

                if ($src) {
                    $width = imagesx($src);
                    $height = imagesy($src);

                    $newWidth = $width;
                    $newHeight = $height;

                    if ($width > $maxWidth) {
                        $newWidth = $maxWidth;
                        $newHeight = (int) round($height * ($maxWidth / $width));
                    }

                    $dst = imagecreatetruecolor($newWidth, $newHeight);

                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $newWidth, $newHeight, $transparent);
                    imagealphablending($dst, true);

                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

                    $filename = uniqid('img_') . '.webp';
                    $fullPath = storage_path("app/public/{$folder}/" . $filename);

                    if (!is_dir(dirname($fullPath))) {
                        mkdir(dirname($fullPath), 0755, true);
                    }

                    imagewebp($dst, $fullPath, $webpQuality);
                    imagedestroy($dst);
                    imagedestroy($src);

                    $imageUrl = asset("storage/{$folder}/" . $filename);
                    return response()->json(['url' => $imageUrl], 200);
                }
            }

            $path = $file->store($folder, 'public');
            $imageUrl = asset('storage/' . $path);
            return response()->json(['url' => $imageUrl], 200);
        }

        return response()->json(['message' => 'No file uploaded'], 400);
    }

    // FAQs CRUD
    public function getFaqs() { return response()->json(Faq::orderBy('sort_order')->get()); }
    public function createFaq(Request $request)
    {
        $data = $request->validate([
            'question' => 'required|string|max:500',
            'answer' => 'required|string|max:5000',
            'sort_order' => 'nullable|integer',
        ]);
        if (!isset($data['sort_order'])) {
            $data['sort_order'] = Faq::count() + 1;
        }
        $faq = Faq::create($data);
        return response()->json(['message' => 'FAQ created successfully', 'faq' => $faq], 201);
    }
    public function updateFaq(Request $request, $id)
    {
        $faq = Faq::findOrFail($id);
        $data = $request->validate([
            'question' => 'required|string|max:500',
            'answer' => 'required|string|max:5000',
            'sort_order' => 'sometimes|integer',
        ]);
        $faq->update($data);
        return response()->json(['message' => 'FAQ updated successfully', 'faq' => $faq]);
    }
    public function deleteFaq($id)
    {
        $faq = Faq::findOrFail($id);
        $faq->delete();
        return response()->json(['message' => 'FAQ deleted successfully']);
    }

    // Success Stories CRUD
    public function getStories() { return response()->json(SuccessStory::latest()->get()); }

    public function createStory(Request $request)
    {
        $data = $request->validate([
            'couple_name' => 'required|string|max:255',
            'date' => 'required|string|max:100',
            'city' => 'required|string|max:100',
            'photo' => 'required|url',
            'quote' => 'required|string|max:2000',
        ]);
        $story = SuccessStory::create($data);
        return response()->json(['message' => 'Success story created successfully', 'story' => $story], 201);
    }
    public function updateStory(Request $request, $id)
    {
        $story = SuccessStory::findOrFail($id);
        $data = $request->validate([
            'couple_name' => 'required|string|max:255',
            'date' => 'required|string|max:100',
            'city' => 'required|string|max:100',
            'photo' => 'required|url',
            'quote' => 'required|string|max:2000',
        ]);
        $story->update($data);
        return response()->json(['message' => 'Success story updated successfully', 'story' => $story]);
    }
    public function deleteStory($id)
    {
        $story = SuccessStory::findOrFail($id);
        $story->delete();
        return response()->json(['message' => 'Success story deleted successfully']);
    }

    // Blog Posts CRUD
    public function getBlogs() { return response()->json(BlogPost::latest()->get()); }
    public function createBlog(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'required|string|max:255|unique:blog_posts,slug',
            'category' => 'required|string|max:100',
            'read_time' => 'required|string|max:50',
            'published_at' => 'required|date',
            'image' => 'required|url',
            'excerpt' => 'required|string|max:1000',
            'body' => 'required|string|max:50000',
        ]);
        $blog = BlogPost::create($data);
        return response()->json(['message' => 'Blog post created successfully', 'blog' => $blog], 201);
    }
    public function updateBlog(Request $request, $id)
    {
        $blog = BlogPost::findOrFail($id);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'required|string|max:255|unique:blog_posts,slug,' . $blog->id,
            'category' => 'required|string|max:100',
            'read_time' => 'required|string|max:50',
            'published_at' => 'required|date',
            'image' => 'required|url',
            'excerpt' => 'required|string|max:1000',
            'body' => 'required|string|max:50000',
        ]);
        $blog->update($data);
        return response()->json(['message' => 'Blog post updated successfully', 'blog' => $blog]);
    }
    public function deleteBlog($id)
    {
        $blog = BlogPost::findOrFail($id);
        $blog->delete();
        return response()->json(['message' => 'Blog post deleted successfully']);
    }
    // Pages CRUD
    public function getPages() { return response()->json(\App\Models\Page::all()); }
    public function createPage(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'required|string|max:255|unique:pages,slug',
            'body' => 'nullable|string|max:50000',
        ]);
        $page = \App\Models\Page::create($data);
        return response()->json(['message' => 'Page created successfully', 'page' => $page], 201);
    }
    public function updatePage(Request $request, $id)
    {
        $page = \App\Models\Page::findOrFail($id);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'required|string|max:255|unique:pages,slug,' . $page->id,
            'body' => 'nullable|string|max:50000',
        ]);
        $page->update($data);
        return response()->json(['message' => 'Page updated successfully', 'page' => $page]);
    }
    public function deletePage($id)
    {
        $page = \App\Models\Page::findOrFail($id);
        $page->delete();
        return response()->json(['message' => 'Page deleted successfully']);
    }

    // Site Settings CRUD
    public function getSettings() {
        $settings = \Illuminate\Support\Facades\Cache::remember('site_settings', 3600, fn() =>
            \App\Models\SiteSetting::all()->pluck('value', 'key')
        );

        if (!empty($settings['razorpay_key_secret'])) {
            $settings['razorpay_key_secret_masked'] = true;
            $settings['razorpay_key_secret'] = '••••••••';
        }
        if (!empty($settings['mail_password'])) {
            $settings['mail_password_masked'] = true;
            $settings['mail_password'] = '••••••••';
        }

        $settings['razorpay_source'] = !empty($settings['razorpay_key_id'])
            ? 'database'
            : (!empty(env('RAZORPAY_KEY_ID')) ? 'env' : 'none');

        return response()->json($settings);
    }
    public function verifyPassword(Request $request)
    {
        $data = $request->validate(['password' => 'required|string']);
        $user = $request->user();
        $lockKey = 'pwd-verify-fail:' . $user->id . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($lockKey, 5)) {
            $seconds = RateLimiter::availableIn($lockKey);
            return response()->json([
                'verified' => false,
                'message' => "Too many incorrect password attempts. Try again in {$seconds} seconds.",
            ], 429);
        }

        if (Hash::check($data['password'], $user->password)) {
            RateLimiter::clear($lockKey);
            return response()->json(['verified' => true]);
        }

        RateLimiter::hit($lockKey, 900);
        return response()->json(['verified' => false, 'message' => 'Incorrect password'], 403);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'settings' => 'required|array',
        ]);
        foreach ($data['settings'] as $key => $value) {
            if (in_array($key, ['razorpay_key_secret', 'mail_password'], true) && ($value === '••••••••' || $value === '')) {
                continue;
            }
            if (in_array($key, ['razorpay_key_secret_masked', 'razorpay_source', 'mail_password_masked'], true)) {
                continue;
            }
            \App\Models\SiteSetting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
        \Illuminate\Support\Facades\Cache::forget('site_settings');
        return response()->json(['message' => 'Settings updated successfully']);
    }

    // Plans CRUD
    public function getPlans() { return response()->json(Plan::all()); }
    public function createPlan(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:50',
            'price' => 'required|integer|min:0',
            'period' => 'required|string|max:30',
            'color' => 'nullable|string|max:255',
            'popular' => 'required|boolean',
            'features' => 'required|array',
            'features.*' => 'string',
            'contact_quota' => 'nullable|integer|min:-1',
            'message_quota' => 'nullable|integer|min:-1',
            'credits' => 'nullable|integer|min:-1',
            'interest_express_limit' => 'nullable|integer|min:-1',
            'profile_show_limit' => 'nullable|integer|min:-1',
            'image_upload_limit' => 'nullable|integer|min:-1',
            'is_active' => 'boolean',
        ]);
        $data['slug'] = strtolower(str_replace(' ', '-', $data['name']));
        $plan = Plan::create($data);
        return response()->json(['message' => 'Plan created successfully', 'plan' => $plan], 201);
    }
    public function updatePlan(Request $request, $id)
    {
        $plan = Plan::findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|max:50',
            'price' => 'required|integer|min:0',
            'period' => 'required|string|max:30',
            'color' => 'nullable|string|max:255',
            'popular' => 'required|boolean',
            'features' => 'required|array',
            'features.*' => 'string',
            'contact_quota' => 'nullable|integer|min:-1',
            'message_quota' => 'nullable|integer|min:-1',
            'credits' => 'nullable|integer|min:-1',
            'interest_express_limit' => 'nullable|integer|min:-1',
            'profile_show_limit' => 'nullable|integer|min:-1',
            'image_upload_limit' => 'nullable|integer|min:-1',
            'is_active' => 'boolean',
        ]);
        $data['slug'] = strtolower(str_replace(' ', '-', $data['name']));
        $plan->update($data);
        return response()->json(['message' => 'Plan updated successfully', 'plan' => $plan]);
    }
    public function deletePlan($id)
    {
        $plan = Plan::findOrFail($id);
        $plan->delete();
        return response()->json(['message' => 'Plan deleted successfully']);
    }

    public function leads(Request $request) {
        $query = Lead::with(['assignedStaff', 'creator', 'notes'])->select('leads.*');
        if ($request->filled('status') && $request->status !== 'All') {
            $query->where('status', $request->status);
        }
        if ($request->filled('assigned_to')) {
            if ($request->assigned_to === 'unassigned') {
                $query->whereNull('assigned_to');
            } else {
                $query->where('assigned_to', $request->assigned_to);
            }
        }
        if ($request->filled('created_by')) {
            $query->where('created_by', $request->created_by);
        }
        if ($request->filled('date_filter')) {
            if ($request->date_filter === 'today') {
                $query->whereDate('created_at', today());
            } elseif ($request->date_filter === 'this_month') {
                $query->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year);
            }
        }
        return response()->json($query->latest()->paginate(20));
    }

    public function createLead(Request $request) {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:100',
            'status' => 'nullable|in:New,Contacted,Qualified,Converted,Rejected',
            'assigned_to' => 'nullable|exists:users,id,role,staff',
        ]);
        
        $data['display_id'] = 'LD' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $data['created_by'] = $request->user()->id;
        if (!isset($data['status'])) $data['status'] = 'New';
        if (!isset($data['source'])) $data['source'] = 'Admin';
        
        $lead = Lead::create($data);
        return response()->json(['message' => 'Lead created successfully', 'lead' => $lead->load('assignedStaff', 'creator')]);
    }

    public function updateLead(Request $request, $id) {
        $lead = Lead::findOrFail($id);
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'email' => 'sometimes|nullable|string|max:255',
            'source' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|in:New,Contacted,Qualified,Converted,Rejected',
            'assigned_to' => 'sometimes|nullable|exists:users,id,role,staff',
        ]);
        $lead->update($data);
        return response()->json(['message' => 'Lead updated', 'lead' => $lead->load('assignedStaff', 'notes')]);
    }

    public function leadNotes($id)
    {
        $lead = Lead::findOrFail($id);
        return response()->json($lead->notes()->with('user:id,name')->get());
    }

    public function addLeadNote(Request $request, $id)
    {
        $lead = Lead::findOrFail($id);
        $data = $request->validate([
            'note' => 'required|string|max:2000',
            'follow_up_at' => 'nullable|date',
            'status' => 'nullable|in:pending,completed,cancelled',
        ]);
        $note = \App\Models\LeadNote::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'note' => $data['note'],
            'follow_up_at' => $data['follow_up_at'] ?? null,
            'status' => $data['status'] ?? 'pending',
        ]);
        return response()->json(['message' => 'Note added', 'note' => $note->load('author:id,name')], 201);
    }

    public function assignLeadToStaff(Request $request, $id)
    {
        $lead = Lead::findOrFail($id);
        $data = $request->validate([
            'assigned_to' => 'required|integer|exists:users,id',
            'duration' => 'nullable|string|in:today,24h,3d,7d',
            'follow_up_at' => 'nullable|date',
            'remark' => 'nullable|string|max:2000',
        ]);

        $staff = User::findOrFail($data['assigned_to']);
        $lead->update(['assigned_to' => $staff->id]);

        $followUpAt = null;
        if (!empty($data['follow_up_at'])) {
            $followUpAt = \Carbon\Carbon::parse($data['follow_up_at']);
        } elseif (!empty($data['duration'])) {
            $followUpAt = match ($data['duration']) {
                'today' => now()->endOfDay(),
                '24h' => now()->addHours(24),
                '3d' => now()->addDays(3),
                '7d' => now()->addDays(7),
                default => null,
            };
        }

        $remarkText = trim((string) ($data['remark'] ?? ''));
        $noteBody = $remarkText !== ''
            ? $remarkText
            : "Assigned to {$staff->name}" . (!empty($data['duration']) ? " (Duration: {$data['duration']})" : '');

        \App\Models\LeadNote::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'note' => $noteBody,
            'follow_up_at' => $followUpAt,
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => "Request {$lead->display_id} assigned to {$staff->name}.",
            'lead' => $lead->fresh(['assignedStaff:id,name', 'notes.author:id,name']),
        ]);
    }

    public function staffDayWiseTracking(Request $request)
    {
        $staffUsers = User::where('role', 'staff')->orderBy('name')->get(['id', 'name']);

        $query = \App\Models\LeadNote::with([
            'author:id,name,role',
            'lead:id,display_id,name,phone,source,status,assigned_to',
            'lead.assignedStaff:id,name',
        ])->latest();

        if ($request->filled('staff_id')) {
            $staffId = (int) $request->staff_id;
            $query->where(function ($q) use ($staffId) {
                $q->where('user_id', $staffId)
                  ->orWhereHas('lead', fn ($l) => $l->where('assigned_to', $staffId));
            });
        } else {
            $staffIds = $staffUsers->pluck('id');
            $query->where(function ($q) use ($staffIds) {
                $q->whereIn('user_id', $staffIds)
                  ->orWhereHas('lead', fn ($l) => $l->whereIn('assigned_to', $staffIds));
            });
        }

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->date);
        }

        $notes = $query->limit(200)->get();

        $grouped = $notes->groupBy(fn ($n) => $n->created_at?->format('Y-m-d') ?? 'Unknown')
            ->map(function ($dayNotes, $date) {
                return [
                    'date' => $date,
                    'count' => $dayNotes->count(),
                    'items' => $dayNotes->map(fn ($n) => [
                        'id' => $n->id,
                        'request_id' => $n->lead?->display_id ?? ('#' . $n->lead_id),
                        'lead_id' => $n->lead_id,
                        'lead_name' => $n->lead?->name ?? 'Unknown',
                        'lead_phone' => $n->lead?->phone ?? '',
                        'source' => $n->lead?->source ?? 'Lead',
                        'lead_status' => $n->lead?->status ?? 'New',
                        'staff_name' => $n->author?->role === 'staff'
                            ? $n->author->name
                            : ($n->lead?->assignedStaff?->name ?? $n->author?->name ?? 'Staff'),
                        'remark' => $n->note,
                        'follow_up_at' => $n->follow_up_at?->toIso8601String(),
                        'note_status' => $n->status,
                        'time' => $n->created_at?->format('h:i A'),
                    ])->values(),
                ];
            })
            ->values();

        return response()->json([
            'staff' => $staffUsers,
            'days' => $grouped,
        ]);
    }

    public function bulkAssign(Request $request) {
        $data = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:leads,id',
            'assigned_to' => 'required|exists:users,id,role,staff',
        ]);
        Lead::whereIn('id', $data['ids'])->update(['assigned_to' => $data['assigned_to']]);
        return response()->json(['message' => count($data['ids']) . ' leads assigned successfully']);
    }

    public function importLeads(Request $request) {
        $request->validate(['file' => 'required|file|mimes:csv,txt|max:2048']);
        $file = $request->file('file');
        $handle = fopen($file->getRealPath(), 'r');
        $headers = fgetcsv($handle);
        $count = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $data = array_combine($headers, $row);
            Lead::create([
                'display_id' => 'L' . strtoupper(uniqid()),
                'name' => $data['name'] ?? $data['Name'] ?? '',
                'phone' => $data['phone'] ?? $data['Phone'] ?? '',
                'email' => $data['email'] ?? $data['Email'] ?? '',
                'source' => $data['source'] ?? $data['Source'] ?? 'Import',
                'status' => 'New',
            ]);
            $count++;
        }
        fclose($handle);
        return response()->json(['message' => "$count leads imported successfully"]);
    }

    public function exportLeads(Request $request) {
        $query = Lead::query();
        if ($request->filled('status') && $request->status !== 'All') {
            $query->where('status', $request->status);
        }
        $leads = $query->latest()->get();
        $filename = 'leads-' . now()->format('Y-m-d') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=$filename",
        ];
        $callback = function () use ($leads) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Name', 'Phone', 'Email', 'Source', 'Status', 'Assigned To', 'Created At']);
            foreach ($leads as $l) {
                fputcsv($handle, [
                    $l->name, $l->phone, $l->email, $l->source, $l->status,
                    $l->assignedStaff?->name ?? '', $l->created_at?->format('Y-m-d') ?? '',
                ]);
            }
            fclose($handle);
        };
        return response()->stream($callback, 200, $headers);
    }

    public function deleteLead($id) {
        $lead = Lead::findOrFail($id);
        $lead->delete();
        return response()->json(['message' => 'Lead deleted']);
    }

    public function bulkDeleteLeads(Request $request) {
        $data = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'exists:leads,id',
        ]);
        Lead::whereIn('id', $data['ids'])->delete();
        return response()->json(['message' => count($data['ids']) . ' leads deleted successfully']);
    }

    public function payments() { return response()->json(Payment::with('user')->latest()->paginate(20)); }

    public function updatePayment(Request $request, $id)
    {
        $payment = Payment::findOrFail($id);
        $data = $request->validate([
            'status' => 'nullable|in:paid,pending,failed,refunded',
            'notes' => 'nullable|string|max:500',
            'razorpay_order_id' => 'nullable|string|max:40',
            'razorpay_payment_id' => 'nullable|string|max:40',
        ]);

        $payment->update($data);
        return response()->json(['message' => 'Payment updated successfully', 'payment' => $payment]);
    }

    public function staff()
    {
        $staff = User::where('role', 'staff')
            ->withCount('assignedLeads')
            ->get()
            ->map(fn ($s) => $this->staffPerformance->formatStaffSummary($s));

        return response()->json($staff);
    }

    public function showStaff($id)
    {
        $staff = User::where('role', 'staff')
            ->withCount('assignedLeads')
            ->findOrFail($id);

        return response()->json($this->staffPerformance->formatStaffDetail($staff));
    }

    public function staffPerformance(Request $request, $id)
    {
        $staff = User::where('role', 'staff')->findOrFail($id);

        $from = $request->query('from', today()->toDateString());
        $to = $request->query('to', today()->toDateString());

        return response()->json(
            $this->staffPerformance->performanceReport($staff, $from, $to)
        );
    }

    public function traffic()
    {
        $logs = \Illuminate\Support\Facades\Cache::get('site_traffic_logs', []);
        if (!is_array($logs)) {
            $logs = [];
        }

        $now = now();
        $todayStr = $now->toDateString();
        $activeSessions = [];
        $todaySessions = [];
        $todayHits = 0;
        $pageCounts = [];

        foreach ($logs as $entry) {
            $ts = !empty($entry['timestamp']) ? \Carbon\Carbon::parse($entry['timestamp']) : null;
            $sid = $entry['session_id'] ?? ($entry['ip'] ?? 'anon');
            $path = $entry['path'] ?? '/';
            $pageCounts[$path] = ($pageCounts[$path] ?? 0) + 1;

            if ($ts && $ts->greaterThanOrEqualTo($now->copy()->subMinutes(5))) {
                $activeSessions[$sid] = true;
            }
            if ($ts && $ts->toDateString() === $todayStr) {
                $todayHits++;
                $todaySessions[$sid] = true;
            }
        }

        arsort($pageCounts);
        $topPages = [];
        foreach (array_slice($pageCounts, 0, 8, true) as $path => $hits) {
            $topPages[] = ['path' => $path, 'hits' => $hits];
        }

        $enquiries = \App\Models\ContactMessage::latest()->take(50)->get();

        return response()->json([
            'active_now' => count($activeSessions),
            'today_visits' => $todayHits,
            'unique_visitors_today' => count($todaySessions),
            'total_tracked' => count($logs),
            'top_pages' => $topPages,
            'recent_visitors' => array_slice($logs, 0, 30),
            'enquiries' => $enquiries,
        ]);
    }

    public function reports()
    {
        $totalRevenue = Payment::where('status', 'paid')->sum('amount');
        $totalUsers = User::where('role', 'member')->count();
        $totalLeads = Lead::count();
        $convertedLeads = Lead::where('status', 'Converted')->count();
        $conversionRate = $totalLeads > 0 ? $convertedLeads . '/' . $totalLeads : '0/0';

        // Revenue trend (last 6 months)
        $revenueTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->subMonths($i);
            $monthRev = Payment::where('status', 'paid')
                ->whereYear('created_at', $month->year)
                ->whereMonth('created_at', $month->month)
                ->sum('amount');
            $monthSignups = User::where('role', 'member')
                ->whereYear('created_at', $month->year)
                ->whereMonth('created_at', $month->month)
                ->count();
            $revenueTrend[] = [
                'month' => $month->format('M'),
                'revenue' => (int) $monthRev,
                'signups' => $monthSignups,
            ];
        }

        // Plan distribution
        $planDist = \App\Models\Plan::withCount(['subscriptions as subscriber_count' => function ($q) {
            $q->where('status', 'active');
        }])->get()->map(fn($p) => [
            'name' => $p->name,
            'value' => (int) $p->subscriber_count,
            'color' => $p->color ?? 'oklch(0.7 0.02 240)',
        ])->values();

        return response()->json([
            'totalRevenue' => $totalRevenue,
            'totalUsers' => $totalUsers,
            'totalLeads' => $totalLeads,
            'conversionRate' => $conversionRate,
            'revenueTrend' => $revenueTrend,
            'planDistribution' => $planDist,
        ]);
    }

    public function uploadStaffLeads(Request $request, $id)
    {
        $staff = User::whereIn('role', ['staff', 'admin'])->findOrFail($id);
        
        $data = $request->validate([
            'leads' => 'required|array',
            'leads.*.name' => 'required|string|max:255',
            'leads.*.phone' => 'required|string|max:20',
            'leads.*.email' => 'nullable|string|max:255',
            'leads.*.source' => 'nullable|string|max:255',
        ]);
        
        $createdLeads = [];
        foreach ($data['leads'] as $leadData) {
            $lead = Lead::create([
                'display_id' => 'L' . strtoupper(substr(uniqid(), -6)),
                'name' => $leadData['name'],
                'phone' => $leadData['phone'],
                'email' => $leadData['email'] ?? null,
                'source' => $leadData['source'] ?? 'Uploaded',
                'status' => 'New',
                'assigned_to' => $staff->id,
            ]);
            
            $createdLeads[] = [
                'id' => $lead->id,
                'name' => $lead->name,
                'phone' => $lead->phone,
                'status' => $lead->status,
                'createdAt' => $lead->created_at ? $lead->created_at->format('Y-m-d') : today()->format('Y-m-d'),
            ];
        }
        
        return response()->json([
            'message' => count($createdLeads) . ' leads uploaded and assigned successfully',
            'leads' => $createdLeads
        ]);
    }

    public function createStaff(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'phone' => 'nullable|string|max:20',
            'role' => 'required|string|exists:roles,name',
        ]);

        if (in_array($data['role'], ['super-admin', 'admin'])) {
            return response()->json(['message' => 'Cannot assign admin roles'], 403);
        }

        $staff = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'phone' => $data['phone'] ?? null,
            'role' => 'staff',
            'email_verified_at' => now(),
        ]);
        
        $staff->assignRole($data['role']);

        return response()->json([
            'message' => 'Staff member created successfully',
            'staff' => $this->staffPerformance->formatStaffSummary($staff),
        ], 201);
    }

    public function updateStaff(Request $request, $id)
    {
        $staff = User::where('role', 'staff')->findOrFail($id);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $staff->id,
            'phone' => 'sometimes|nullable|string|max:20',
            'password' => 'sometimes|nullable|string|min:8',
            'role' => 'sometimes|string|exists:roles,name',
        ]);

        if (!empty($data['role']) && in_array($data['role'], ['super-admin', 'admin'], true)) {
            return response()->json(['message' => 'Cannot assign admin roles'], 403);
        }

        $updateData = collect($data)->except(['password', 'role'])->toArray();
        if (!empty($data['password'])) {
            $updateData['password'] = Hash::make($data['password']);
        }

        $staff->update($updateData);
        if (!empty($data['role'])) {
            $staff->syncRoles([$data['role']]);
        }

        return response()->json([
            'message' => 'Staff member updated successfully',
            'staff' => $this->staffPerformance->formatStaffSummary($staff->fresh()),
        ]);
    }

    public function deleteStaff($id)
    {
        $staff = User::where('role', 'staff')->findOrFail($id);
        $staff->delete();

        return response()->json(['message' => 'Staff member deleted successfully']);
    }

    // ─── Reference Data Management ─────────────────────────────────────

    public function getReligions()
    {
        return response()->json(Religion::orderBy('name')->get(['id', 'name']));
    }

    public function getCastes(Request $request)
    {
        $query = Caste::orderBy('name');
        if ($request->filled('religion_id')) {
            $query->where('religion_id', $request->religion_id);
        }
        return response()->json($query->get(['id', 'religion_id', 'name']));
    }

    public function getAllReferenceData()
    {
        return response()->json([
            'religions' => Religion::orderBy('name')->get(),
            'castes' => Caste::with('religion')->orderBy('name')->get(),
            'states' => State::orderBy('name')->get(),
            'cities' => City::with('state')->orderBy('name')->get(),
            'blood_groups' => BloodGroup::orderBy('name')->get(),
        ]);
    }

    public function createReligion(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:100']);
        $maxId = Religion::max('id') ?? 0;
        $religion = Religion::create(['id' => $maxId + 1, 'name' => $data['name']]);
        Cache::forget('ref:religions');
        return response()->json($religion, 201);
    }

    public function updateReligion(Request $request, $id)
    {
        $religion = Religion::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:100']);
        $religion->update($data);
        Cache::forget('ref:religions');
        return response()->json($religion);
    }

    public function toggleReligion($id)
    {
        $religion = Religion::findOrFail($id);
        $religion->update(['is_active' => !$religion->is_active]);
        Cache::forget('ref:religions');
        return response()->json(['message' => 'Religion status toggled', 'is_active' => $religion->fresh()->is_active]);
    }

    public function createCaste(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'religion_id' => 'required|exists:religions,id',
        ]);
        $maxId = Caste::max('id') ?? 0;
        $caste = Caste::create(['id' => $maxId + 1, 'name' => $data['name'], 'religion_id' => $data['religion_id']]);
        Cache::forever('ref:castes:v', ((int) Cache::get('ref:castes:v', 1)) + 1);
        return response()->json($caste->load('religion'), 201);
    }

    public function updateCaste(Request $request, $id)
    {
        $caste = Caste::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:100', 'religion_id' => 'nullable|exists:religions,id']);
        $caste->update($data);
        Cache::forever('ref:castes:v', ((int) Cache::get('ref:castes:v', 1)) + 1);
        return response()->json($caste->load('religion'));
    }

    public function toggleCaste($id)
    {
        $caste = Caste::findOrFail($id);
        $caste->update(['is_active' => !$caste->is_active]);
        Cache::forever('ref:castes:v', ((int) Cache::get('ref:castes:v', 1)) + 1);
        return response()->json(['message' => 'Caste status toggled', 'is_active' => $caste->fresh()->is_active]);
    }

    public function createState(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:255']);
        $maxId = State::max('id') ?? 0;
        $state = State::create(['id' => $maxId + 1, 'name' => $data['name']]);
        Cache::forget('ref:states');
        return response()->json($state, 201);
    }

    public function updateState(Request $request, $id)
    {
        $state = State::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:255']);
        $state->update($data);
        Cache::forget('ref:states');
        return response()->json($state);
    }

    public function toggleState($id)
    {
        $state = State::findOrFail($id);
        $state->update(['is_active' => !$state->is_active]);
        Cache::forget('ref:states');
        return response()->json(['message' => 'State status toggled', 'is_active' => $state->fresh()->is_active]);
    }

    public function createCity(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'state_id' => 'required|exists:states,id',
        ]);
        $maxId = City::max('id') ?? 0;
        $city = City::create(['id' => $maxId + 1, 'name' => $data['name'], 'state_id' => $data['state_id']]);
        Cache::forever('ref:cities:v', ((int) Cache::get('ref:cities:v', 1)) + 1);
        return response()->json($city->load('state'), 201);
    }

    public function updateCity(Request $request, $id)
    {
        $city = City::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:255', 'state_id' => 'nullable|exists:states,id']);
        $city->update($data);
        Cache::forever('ref:cities:v', ((int) Cache::get('ref:cities:v', 1)) + 1);
        return response()->json($city->load('state'));
    }

    public function toggleCity($id)
    {
        $city = City::findOrFail($id);
        $city->update(['is_active' => !$city->is_active]);
        Cache::forever('ref:cities:v', ((int) Cache::get('ref:cities:v', 1)) + 1);
        return response()->json(['message' => 'City status toggled', 'is_active' => $city->fresh()->is_active]);
    }

    public function getBloodGroups()
    {
        return response()->json(BloodGroup::orderBy('name')->get());
    }

    public function createBloodGroup(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:20', 'name_ta' => 'nullable|string|max:50']);
        $bg = BloodGroup::create($data);
        return response()->json($bg, 201);
    }

    public function updateBloodGroup(Request $request, $id)
    {
        $bg = BloodGroup::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:20', 'name_ta' => 'nullable|string|max:50']);
        $bg->update($data);
        return response()->json($bg);
    }

    public function toggleBloodGroup($id)
    {
        $bg = BloodGroup::findOrFail($id);
        $bg->update(['is_active' => !$bg->is_active]);
        return response()->json(['message' => 'Blood group status toggled', 'is_active' => $bg->fresh()->is_active]);
    }

    // ─── Delete ────────────────────────────────────────────────────────

    public function deleteReligion($id)
    {
        $religion = Religion::findOrFail($id);
        $religion->delete();
        Cache::forget('ref:religions');
        return response()->json(['message' => 'Religion deleted']);
    }

    public function deleteCaste($id)
    {
        $caste = Caste::findOrFail($id);
        $caste->delete();
        Cache::forever('ref:castes:v', ((int) Cache::get('ref:castes:v', 1)) + 1);
        return response()->json(['message' => 'Caste deleted']);
    }

    public function deleteState($id)
    {
        $state = State::findOrFail($id);
        $state->delete();
        Cache::forget('ref:states');
        return response()->json(['message' => 'State deleted']);
    }

    public function deleteCity($id)
    {
        $city = City::findOrFail($id);
        $city->delete();
        Cache::forever('ref:cities:v', ((int) Cache::get('ref:cities:v', 1)) + 1);
        return response()->json(['message' => 'City deleted']);
    }

    public function deleteBloodGroup($id)
    {
        $bg = BloodGroup::findOrFail($id);
        $bg->delete();
        return response()->json(['message' => 'Blood group deleted']);
    }

    public function bulkUploadUsers(Request $request)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $request->validate([
            'users' => 'required|array|min:1',
            'users.*.email' => 'required|email',
            'users.*.gender' => 'required|in:male,female,other,Male,Female,Other',
            'users.*.password' => 'nullable|string',
        ]);

        $createdUsers = [];
        $skippedEmails = [];
        $errors = [];

        foreach ($request->users as $index => $raw) {
            $userData = $this->normalizeBulkUserRow(is_array($raw) ? $raw : []);

            try {
                if (empty($userData['name']) || empty($userData['email']) || empty($userData['phone']) || empty($userData['gender'])) {
                    $errors[] = 'Row ' . ($index + 1) . ': name, email, phone, and gender are required.';
                    continue;
                }

                $existingUser = \App\Models\User::where('email', $userData['email'])->first();
                if ($existingUser) {
                    $profile = $existingUser->profile;
                    if ($profile) {
                        if (!empty($userData['profile_pic'])) {
                            $profile->update(['photo' => $userData['profile_pic']]);
                        }
                        if (!empty($userData['gallery']) && is_array($userData['gallery'])) {
                            foreach ($userData['gallery'] as $gIndex => $imageUrl) {
                                if (!empty($imageUrl)) {
                                    \App\Models\ProfileGallery::updateOrCreate([
                                        'member_profile_id' => $profile->id,
                                        'image_url' => $imageUrl,
                                    ], [
                                        'sort_order' => $gIndex,
                                    ]);
                                }
                            }
                        }
                    }
                    $skippedEmails[] = $userData;
                    continue;
                }

                $user = $this->memberUserService->create([
                    'name' => $userData['name'],
                    'email' => $userData['email'],
                    'phone' => $userData['phone'],
                    'gender' => strtolower($userData['gender']),
                    'password' => (!empty($userData['password']) && strlen($userData['password']) >= 6)
                        ? $userData['password']
                        : 'pass' . random_int(1000, 9999),
                    'dob' => $userData['dob'] ?? null,
                    'religion' => $userData['religion'] ?? null,
                    'community' => $userData['community'] ?? null,
                    'city' => $userData['city'] ?? null,
                    'state' => $userData['state'] ?? null,
                    'mother_tongue' => $userData['mother_tongue'] ?? null,
                    'profile_for' => $userData['profile_for'] ?? null,
                ]);

                $profile = $user->profile()->firstOrCreate(
            [],
            ['display_id' => 'DM-' . str_pad((string) $user->id, 5, '0', STR_PAD_LEFT)]
        );
                if (!empty($userData['profile_pic']) && $profile) {
                    $profile->update(['photo' => $userData['profile_pic']]);
                }

                if (!empty($userData['gallery']) && is_array($userData['gallery']) && $profile) {
                    foreach ($userData['gallery'] as $gIndex => $imageUrl) {
                        if (!empty($imageUrl)) {
                            \App\Models\ProfileGallery::create([
                                'member_profile_id' => $profile->id,
                                'image_url' => $imageUrl,
                                'sort_order' => $gIndex,
                            ]);
                        }
                    }
                }

                $createdUsers[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'display_id' => $profile?->display_id,
                ];
            } catch (\Exception $e) {
                $errors[] = 'Row ' . ($index + 1) . ' (' . ($userData['email'] ?? 'unknown') . '): ' . $e->getMessage();
            }
        }

        return response()->json([
            'message' => count($createdUsers) . ' users created successfully'
                . (count($errors) > 0 ? ', ' . count($errors) . ' errors' : '')
                . (count($skippedEmails) > 0 ? ', ' . count($skippedEmails) . ' duplicates skipped' : ''),
            'created' => $createdUsers,
            'skipped' => $skippedEmails,
            'errors' => $errors,
        ], count($errors) > 0 && count($createdUsers) === 0 ? 422 : 201);
    }

    /**
     * Normalize bulk rows to matri fields; also accepts public_html CSV aliases
     * (firstname/lastname, mobile, birth_date, caste).
     */
    private function normalizeBulkUserRow(array $row): array
    {
        $get = function (array $keys, $default = null) use ($row) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $row) && $row[$key] !== '' && $row[$key] !== null) {
                    return is_string($row[$key]) ? trim($row[$key]) : $row[$key];
                }
            }
            return $default;
        };

        $name = $get(['name', 'full_name', 'fullname']);
        if (!$name) {
            $first = $get(['firstname', 'first_name'], '');
            $last = $get(['lastname', 'last_name'], '');
            $name = trim($first . ' ' . $last) ?: null;
        }

        $gallery = $get(['gallery'], []);
        if (is_string($gallery)) {
            $decoded = json_decode($gallery, true);
            $gallery = is_array($decoded)
                ? $decoded
                : array_values(array_filter(array_map('trim', preg_split('/[|;]/', $gallery) ?: [])));
        }
        if (!is_array($gallery)) {
            $gallery = [];
        }

        return [
            'name' => $name,
            'email' => $get(['email']),
            'phone' => $get(['phone', 'mobile']),
            'gender' => $get(['gender']),
            'password' => $get(['password']),
            'dob' => $get(['dob', 'birth_date', 'date_of_birth']),
            'religion' => $get(['religion']),
            'community' => $get(['community', 'caste']),
            'city' => $get(['city']),
            'state' => $get(['state']),
            'mother_tongue' => $get(['mother_tongue']),
            'profile_for' => $get(['profile_for']),
            'profile_pic' => $get(['profile_pic', 'photo', 'image']),
            'gallery' => $gallery,
            'profile_pic_filename' => $get(['profile_pic_filename', 'photo_filename']),
            'gallery_filenames' => $get(['gallery_filenames']),
        ];
    }

    public function addUserCredits(Request $request, $id)
    {
        $request->validate([
            'credits' => 'required|integer|min:0|max:99999',
            'contact_quota' => 'nullable|integer|min:0|max:99999',
            'message_quota' => 'nullable|integer|min:0|max:99999',
        ]);

        $user = $this->resolveUserByIdOrDisplay($id);

        $user->increment('credits', $request->credits);
        if ($request->has('contact_quota')) {
            $user->increment('contact_quota', $request->contact_quota);
        }
        if ($request->has('message_quota')) {
            $user->increment('message_quota', $request->message_quota);
        }

        return response()->json([
            'message' => "Added {$request->credits} credits to {$user->name}",
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'credits' => $user->credits,
                'contact_quota' => $user->contact_quota,
                'message_quota' => $user->message_quota,
            ],
        ]);
    }

    // ---- Roles & Permissions (Spatie, same flow as public_html RoleController) ----

    public function getRoles()
    {
        $roles = \Spatie\Permission\Models\Role::with('permissions')
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get();

        return response()->json($roles);
    }

    public function getPermissions()
    {
        $permissions = \Spatie\Permission\Models\Permission::where('guard_name', 'web')
            ->orderBy('name')
            ->get();

        return response()->json($permissions);
    }

    public function createRole(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:roles,name,NULL,id,guard_name,web',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
        ]);

        $name = strtolower(trim($validated['name']));
        $name = str_replace(' ', '-', $name);

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $role = \Spatie\Permission\Models\Role::create([
            'name' => $name,
            'guard_name' => 'web',
        ]);

        $permissionNames = $this->resolvePermissionNames($validated['permissions'] ?? []);
        $role->syncPermissions($permissionNames);

        return response()->json([
            'message' => 'Role created successfully',
            'role' => $role->load('permissions'),
        ], 201);
    }

    public function updateRole(Request $request, $id)
    {
        $role = \Spatie\Permission\Models\Role::where('guard_name', 'web')->findOrFail($id);

        $systemRoles = ['super-admin', 'admin', 'manager', 'staff'];
        $isSystem = in_array($role->name, $systemRoles, true);

        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:roles,name,' . $role->id . ',id,guard_name,web',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
        ]);

        if (!$isSystem) {
            $name = strtolower(trim($validated['name']));
            $name = str_replace(' ', '-', $name);
            $role->name = $name;
            $role->save();
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $permissionNames = $this->resolvePermissionNames($validated['permissions'] ?? []);
        $role->syncPermissions($permissionNames);

        // Sync manager_permissions site setting when updating the manager role
        if ($role->name === 'manager') {
            $managerPerms = [];
            foreach ($permissionNames as $perm) {
                // Extract module name (before dot) or use the permission name itself
                $key = str_contains($perm, '.') ? explode('.', $perm)[0] : $perm;
                $managerPerms[$key] = true;
            }
            \App\Models\SiteSetting::updateOrCreate(
                ['key' => 'manager_permissions'],
                ['value' => json_encode($managerPerms)]
            );
            \Illuminate\Support\Facades\Cache::forget('site_settings');
            \Illuminate\Support\Facades\Cache::forget('manager_permissions');
        }

        return response()->json([
            'message' => 'Role updated successfully',
            'role' => $role->fresh()->load('permissions'),
        ]);
    }

    public function deleteRole($id)
    {
        $role = \Spatie\Permission\Models\Role::where('guard_name', 'web')->findOrFail($id);

        if (in_array($role->name, ['super-admin', 'admin', 'manager', 'staff'], true)) {
            return response()->json(['message' => 'Cannot delete system roles.'], 403);
        }

        $role->delete();
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        return response()->json(['message' => 'Role deleted successfully.']);
    }

    /**
     * Keep only permissions that exist for the web guard (same idea as public_html syncPermissions).
     */
    private function resolvePermissionNames(array $permissions): array
    {
        $names = array_values(array_unique(array_filter(array_map('strval', $permissions))));

        if ($names === []) {
            return [];
        }

        return \Spatie\Permission\Models\Permission::where('guard_name', 'web')
            ->whereIn('name', $names)
            ->pluck('name')
            ->toArray();
    }
}
