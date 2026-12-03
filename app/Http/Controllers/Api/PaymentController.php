<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\GpayConfigService;
use App\Services\RazorpayConfigService;
use Illuminate\Http\Request;
use Exception;

class PaymentController extends Controller
{
    public function __construct(
        private RazorpayConfigService $razorpay,
        private GpayConfigService $gpay,
    ) {}
    public function index(Request $request)
    {
        return response()->json($request->user()->payments()->latest()->paginate(20));
    }

    public function createOrder(Request $request)
    {
        $request->validate([
            'amount' => 'required|numeric',
            'plan_id' => 'required',
            'notes' => 'nullable|string|max:500',
            'gateway' => 'nullable|in:razorpay,gpay',
        ]);

        $gateway = $request->gateway ?? 'razorpay';

        if ($gateway === 'gpay' && !$this->gpay->isConfigured()) {
            return response()->json(['error' => 'Google Pay gateway is not configured'], 503);
        }

        if (!$this->razorpay->isConfigured()) {
            return response()->json(['error' => 'Payment gateway is not configured'], 503);
        }

        $api = $this->razorpay->api();

        try {
            $orderData = [
                'receipt'         => 'rcptid_' . time(),
                'amount'          => $request->amount * 100,
                'currency'        => 'INR',
                'payment_capture' => 1,
            ];

            if ($request->filled('notes')) {
                $orderData['notes'] = ['source' => $request->notes];
            }

            $razorpayOrder = $api->order->create($orderData);

            return response()->json([
                'order_id' => $razorpayOrder['id'],
                'amount' => $orderData['amount'],
                'currency' => $orderData['currency'],
                'key' => $this->razorpay->keyId(),
                'gateway' => $gateway,
                'merchant_name' => $gateway === 'gpay'
                    ? $this->gpay->merchantName() ?: 'Google Pay'
                    : 'Diya Matrimony',
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function verifyPayment(Request $request)
    {
        $request->validate([
            'razorpay_order_id' => 'required|string',
            'razorpay_payment_id' => 'required|string',
            'razorpay_signature' => 'required|string',
            'plan_id' => 'required',
            'notes' => 'nullable|string|max:500',
        ]);

        if (!$this->razorpay->isConfigured()) {
            return response()->json(['success' => false, 'error' => 'Payment gateway is not configured'], 503);
        }

        $api = $this->razorpay->api();

        try {
            $attributes = [
                'razorpay_order_id' => $request->razorpay_order_id,
                'razorpay_payment_id' => $request->razorpay_payment_id,
                'razorpay_signature' => $request->razorpay_signature
            ];

            $api->utility->verifyPaymentSignature($attributes);

            $plan = Plan::findOrFail($request->plan_id);
            $user = $request->user();

            $periodLow = strtolower($plan->period);
            $num = (int)filter_var($periodLow, FILTER_SANITIZE_NUMBER_INT) ?: 1;
            $periodDays = match (true) {
                str_contains($periodLow, 'year') => 365,
                str_contains($periodLow, 'lifetime') => 36500,
                default => $num * 30,
            };

            // Expire active subscriptions with a different plan
            $user->subscriptions()->where('status', 'active')->where('plan_id', '!=', $plan->id)->update(['status' => 'expired']);

            // Check if subscription for this plan already exists
            $existingSub = $user->subscriptions()->where('status', 'active')->where('plan_id', $plan->id)->first();
            
            if (!$existingSub) {
                $subscription = Subscription::create([
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'starts_at' => now(),
                    'ends_at' => now()->addDays($periodDays),
                ]);
            } else {
                $subscription = $existingSub;
                $subscription->update(['ends_at' => now()->addDays($periodDays), 'status' => 'active']);
            }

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

            Payment::create([
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'invoice_id' => 'INV-' . strtoupper(uniqid()),
                'plan_label' => $plan->name,
                'amount' => $plan->price,
                'status' => 'paid',
                'paid_at' => now(),
                'notes' => $request->notes ?? $request->header('Origin') ?? request()->getHost(),
                'razorpay_order_id' => $request->razorpay_order_id,
                'razorpay_payment_id' => $request->razorpay_payment_id,
            ]);

            return response()->json(['success' => true, 'message' => 'Payment successful']);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 400);
        }
    }

    public function requestPlan(Request $request)
    {
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:plans,id',
            'phone' => 'nullable|string|max:25',
        ]);

        $user = $request->user()->load('profile');
        $plan = Plan::findOrFail($data['plan_id']);
        $enteredPhone = trim((string) ($data['phone'] ?? ''));
        $contactPhone = $enteredPhone !== '' ? $enteredPhone : ($user->phone ?: 'Not provided');
        $profileId = $user->profile?->display_id ?? ('#' . $user->id);

        $lead = \App\Models\Lead::create([
            'display_id' => 'PR' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)),
            'name' => $user->name,
            'phone' => $contactPhone,
            'email' => $user->email,
            'source' => 'Plan Request',
            'status' => 'New',
            'created_by' => $user->id,
        ]);

        \App\Models\LeadNote::create([
            'lead_id' => $lead->id,
            'user_id' => $user->id,
            'note' => "[TAG:Plan Request] [USER_ID:{$profileId}] Requested {$plan->name} (Rs {$plan->price})",
        ]);

        $mailSent = false;
        try {
            $smtpUser = \App\Models\SiteSetting::where('key', 'mail_username')->value('value');
            $smtpPass = \App\Models\SiteSetting::where('key', 'mail_password')->value('value');
            $smtpHost = \App\Models\SiteSetting::where('key', 'mail_host')->value('value') ?: config('mail.mailers.smtp.host', 'mail.diyamatrimony.in');
            $smtpPort = (int) (\App\Models\SiteSetting::where('key', 'mail_port')->value('value') ?: config('mail.mailers.smtp.port', 465));
            $smtpScheme = \App\Models\SiteSetting::where('key', 'mail_scheme')->value('value') ?: ($smtpPort === 465 ? 'smtps' : 'smtp');
            $fromName = \App\Models\SiteSetting::where('key', 'mail_from_name')->value('value') ?: config('mail.from.name', 'Diya Matrimony');

            if (!empty($smtpUser) && !empty($smtpPass)) {
                config([
                    'mail.default' => 'smtp',
                    'mail.mailers.smtp.transport' => 'smtp',
                    'mail.mailers.smtp.scheme' => $smtpScheme,
                    'mail.mailers.smtp.host' => $smtpHost,
                    'mail.mailers.smtp.port' => $smtpPort,
                    'mail.mailers.smtp.username' => $smtpUser,
                    'mail.mailers.smtp.password' => $smtpPass,
                    'mail.from.address' => $smtpUser,
                    'mail.from.name' => $fromName,
                ]);
            }

            $savedNotifyEmail = trim((string) \App\Models\SiteSetting::where('key', 'mail_notify_to')->value('value'));
            $adminEmails = $savedNotifyEmail !== ''
                ? [$savedNotifyEmail]
                : \App\Models\User::where('role', 'admin')
                    ->whereNotNull('email')
                    ->where('email', '!=', '')
                    ->pluck('email')
                    ->unique()
                    ->values()
                    ->all();

            $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5173')), '/');
            $activateUrl = "{$frontendUrl}/admin?tab=planRequests&requestId={$lead->id}&planId={$plan->id}";

            if (count($adminEmails) > 0) {
                $body = "New Plan / Top-Up Activation Request — Diya Matrimony\n\n"
                    . "User Name: {$user->name}\n"
                    . "Profile ID: {$profileId}\n"
                    . "Email: {$user->email}\n"
                    . "Registered Phone: " . ($user->phone ?: 'N/A') . "\n"
                    . "Entered Mobile: " . ($enteredPhone ?: 'Not provided') . "\n\n"
                    . "Requested Plan: {$plan->name}\n"
                    . "Price: Rs {$plan->price}\n"
                    . "Interest Credits: " . ($plan->credits ?? 0) . "\n"
                    . "Contact Views: " . ($plan->contact_quota ?? 0) . "\n"
                    . "Direct Chats: " . ($plan->message_quota ?? 0) . "\n\n"
                    . "Click below to open Admin Panel and enable Premium for this user:\n"
                    . "{$activateUrl}\n";

                foreach ($adminEmails as $adminEmail) {
                    \App\Services\MailDispatchService::queueRaw(
                        $adminEmail,
                        "Plan Request: {$plan->name} — {$user->name}",
                        $body
                    );
                }
                $mailSent = true;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Plan request mail failed: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Your plan activation request has been sent to our team. Staff will contact you and enable your plan shortly.',
            'lead_id' => $lead->id,
            'mail_sent' => $mailSent,
            'activate_url' => $activateUrl ?? null,
        ], 201);
    }
}
