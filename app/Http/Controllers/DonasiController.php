<?php

namespace App\Http\Controllers;

use App\Helpers\Fonnte;
use App\Jobs\AutoExpireDonationJob;
use App\Jobs\SendPendingDonationReminder;
use App\Models\Donation;
use App\Models\ProgramDonasi;
use App\Support\MidtransFeeEstimator;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use App\Http\Requests\StoreDonationRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Config;
use Midtrans\Snap;

class DonasiController extends Controller
{
    private MidtransFeeEstimator $feeEstimator;

    public function __construct()
    {
        Config::$serverKey = config('services.midtrans.serverKey');
        Config::$isProduction = config('services.midtrans.is_production');
        Config::$isSanitized = config('services.midtrans.is_sanitized');
        Config::$is3ds = config('services.midtrans.is_3ds');
        $this->feeEstimator = new MidtransFeeEstimator();
    }

    public function store(StoreDonationRequest $request, $programDonasiId)
    {
        try {
            $programDonasi = ProgramDonasi::findOrFail($programDonasiId);

            if ($programDonasi->status !== 'active') {
                return response()->json([
                    'message' => 'Program donasi saat ini tidak aktif.',
                ], 422);
            }

            $snapToken = null;
            $donation = null;
            $userId = null;

            if (auth()->check()) {
                $userId = auth()->user()->id;
            } elseif ($request->donor_email) {
                $exitingUser = User::where('email', $request->donor_email)->first();
                if ($exitingUser) {
                    $userId = $exitingUser->id;
                }
            }
            
            // ✅ Ambil data yang TERVALIDASI saja
            $validated = $request->validated();

            DB::transaction(function () use ($validated, $programDonasi, &$snapToken, &$donation, $userId) {
                // 1. CREATE DONATION
                $timestamp = now();
                $donation = Donation::create([
                    'donation_code' => 'DON-' . $timestamp->format('YmdHis') . '-' . Str::upper(Str::random(8)),
                    'program_donasi_id' => $programDonasi->id,
                    'donor_name' => $validated['donor_name'],
                    'donor_phone' => $validated['donor_phone'],
                    'donor_email' => $validated['donor_email'],
                    'donation_type' => $validated['donation_type'],
                    'amount' => $validated['amount'],
                    'gross_amount' => $validated['amount'],
                    'note' => $validated['note'] ?? null,
                    'status' => 'unpaid',
                    'user_id' => $userId,
                    'expires_at' => $timestamp->copy()->addHours(24),
                    // 📊 UTM Tracking - Ambil dari session
                    'utm_source' => session('utm_source'),
                    'utm_medium' => session('utm_medium'),
                    'utm_campaign' => session('utm_campaign'),
                ]);

                // 2. MIDTRANS PAYLOAD
                $payload = [
                    'transaction_details' => [
                        'order_id' => $donation->donation_code,
                        'gross_amount' => $donation->amount,
                    ],
                    'customer_details' => [
                        'first_name' => $donation->donor_name,
                        'email' => $donation->donor_email ?: ($donation->donor_phone . '@guest.ayobuatbaik.com'),
                        'phone' => $donation->donor_phone,
                    ],
                    'item_details' => [
                        [
                            'id' => $donation->id,
                            'price' => $donation->amount,
                            'quantity' => 1,
                            'name' => ucwords(str_replace('_', ' ', $donation->donation_type)),
                        ],
                    ],
                    'expiry' => [
                        'start_time' => $timestamp->format('Y-m-d H:i:s O'),
                        'unit' => 'hour',
                        'duration' => 24,
                    ],
                ];

                // 3. GET SNAP TOKEN
                try {
                    $snapToken = Snap::getSnapToken($payload);
                } catch (Exception $e) {
                    // Log::error('MIDTRANS ERROR: ' . $e->getMessage());
                    throw new Exception('Gagal membuat snap token. Transaksi dibatalkan.');
                }

                // Simpan snap_token
                $donation->update([
                    'snap_token' => $snapToken,
                ]);
            });

            // 4. CEK KEBERHASILAN ASIGNMENT
            if ($donation === null) {
                throw new Exception('Gagal membuat data donasi. Transaksi dibatalkan.');
            }

            Log::debug("Donation {$donation->donation_code} created.");

            // 🔥 META PIXEL: Server-Side Tracking (AddPaymentInfo)
            $this->sendMetaPixelEvent(
                'AddPaymentInfo',
                [
                    'content_name' => $programDonasi->title,
                    'content_category' => 'Donation',
                    'content_ids' => [$programDonasi->id],
                    'value' => $donation->amount,
                    'currency' => 'IDR',
                    'transaction_id' => $donation->donation_code,
                ],
                $donation,
                $donation->donation_code,
            );

            return response()->json([
                'snap_token' => $snapToken,
                'donation_code' => $donation->donation_code,
            ]);
        } catch (Exception $e) {
            Log::error('Donation store failed', [
                'program_id' => $programDonasiId,
                'error' => $e->getMessage(),
            ]);

            return response()->json(
                [
                    'message' => 'Gagal memproses donasi. Silakan coba lagi.',
                ],
                500,
            );
        }
    }

    public function notification(Request $request)
    {
        $serverKey = (string) config('services.midtrans.serverKey');
        if ($serverKey === '') {
            Log::error('Midtrans notification rejected: serverKey not configured');

            return response()->json(['message' => 'Server configuration error'], 500);
        }

        $orderId = (string) $request->input('order_id', '');
        $statusCode = (string) $request->input('status_code', '');
        $grossAmount = (string) $request->input('gross_amount', '');
        $signatureKey = (string) $request->input('signature_key', '');

        if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $signatureKey === '') {
            Log::warning('Midtrans notification rejected: missing required signature fields', [
                'order_id' => $orderId,
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid notification payload'], 400);
        }

        $expectedSignature = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
        if (! hash_equals($expectedSignature, $signatureKey)) {
            Log::warning('Midtrans notification rejected: invalid signature', [
                'order_id' => $orderId,
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        // Log callback tanpa data sensitif
        Log::debug('Midtrans callback received', [
            'order_id' => $orderId,
            'status' => $request->input('transaction_status'),
        ]);

        $notif = $request->all();
        $postCommitContext = null;

        $txResult = DB::transaction(function () use ($notif, $orderId, &$postCommitContext) {
            $txStatus = (string) ($notif['transaction_status'] ?? '');
            $fraudStatus = (string) ($notif['fraud_status'] ?? '');

            // Extract original order_id (remove -R suffix if present) and use exact lookup
            $originalOrderId = explode('-R', $orderId)[0];
            $lookupCodes = array_values(array_unique(array_filter([$orderId, $originalOrderId])));

            $donation = Donation::with('program')
                ->whereIn('donation_code', $lookupCodes)
                ->lockForUpdate()
                ->first();

            if (! $donation) {
                return ['code' => 404, 'message' => 'Donation not found'];
            }

            // Guard against tampered gross_amount relative to stored donation amount
            $notifGrossAmount = $this->parseMoneyValue($notif['gross_amount'] ?? null);
            if ($notifGrossAmount !== null && $donation->isMidtransDonation() && $notifGrossAmount !== (int) $donation->amount) {
                Log::critical('Midtrans gross_amount mismatch', [
                    'donation_code' => $donation->donation_code,
                    'expected' => $donation->amount,
                    'received' => $notifGrossAmount,
                ]);

                return ['code' => 422, 'message' => 'Amount mismatch'];
            }

            $oldStatus = $donation->status;

            // Never downgrade or re-process an already settled donation
            if ($oldStatus === 'success') {
                return ['code' => 200, 'message' => 'OK'];
            }

            $donation->fill($this->buildFinancialTrackingUpdates($notif, $donation));
            $donation->save();

            $targetStatus = match ($txStatus) {
                'capture' => match ($fraudStatus) {
                    'challenge' => 'pending',
                    'deny' => 'failed',
                    default => 'success',
                },
                'settlement' => 'success',
                'pending' => 'pending',
                'expire' => 'expired',
                'cancel', 'deny' => 'failed',
                default => null,
            };

            if ($targetStatus === 'success') {
                $donation->setStatusSuccess();
                if ($donation->program) {
                    $donation->program->increment('collected_amount', $donation->amount);
                }

                Cache::forget('dashboard_stats');
                Cache::forget('featured_programs');
                Cache::forget('other_programs');
                Cache::forget('latest_prayers');
                Cache::forget("donors_count_{$donation->program_donasi_id}");

                $postCommitContext = [
                    'donation' => $donation,
                    'programName' => $donation->program?->title ?? 'Program Donasi',
                ];
            } elseif ($targetStatus === 'pending' && $oldStatus !== 'pending') {
                $donation->setStatusPending();
                Log::debug("Status PENDING: {$donation->donation_code}");
            } elseif ($targetStatus === 'expired' && $oldStatus !== 'expired') {
                $donation->setStatusExpired();
                Log::debug("Status {$orderId} changed to expired");
            } elseif ($targetStatus === 'failed' && $oldStatus !== 'failed') {
                $donation->setStatusFailed();
                Log::debug("Status {$orderId} changed to {$txStatus}");
            }

            return ['code' => 200, 'message' => 'OK'];
        });

        if ($txResult['code'] !== 200) {
            return response()->json(['message' => $txResult['message']], $txResult['code']);
        }

        // Dispatch external notifications after DB lock is released
        if ($postCommitContext !== null) {
            /** @var Donation $settledDonation */
            $settledDonation = $postCommitContext['donation'];
            $programName = $postCommitContext['programName'];
            $phone = preg_replace('/^0/', '62', (string) $settledDonation->donor_phone);
            $amount = number_format($settledDonation->amount, 0, ',', '.');

            $this->sendMetaPixelEvent(
                'Donate',
                [
                    'content_name' => $programName,
                    'content_category' => 'Donation',
                    'content_ids' => [$settledDonation->program_donasi_id],
                    'value' => $settledDonation->amount,
                    'currency' => 'IDR',
                    'transaction_id' => $settledDonation->donation_code,
                ],
                $settledDonation,
                $settledDonation->donation_code,
            );

            $message = "Assalamualaikum Warahmatullahi Wabarakatuh 🙏
Terima kasih *{$settledDonation->donor_name}* atas donasi Anda.
📌 *Status:* BERHASIL
📌 *Program:* {$programName}
📌 *Nominal:* Rp {$amount}
Semoga Allah membalas semua kebaikan Anda. Aamiin 🤲";
            Log::debug("WA SUCCESS sent for {$settledDonation->donation_code}");
            Fonnte::send($phone, $message);
        }

        return response()->json(['message' => 'OK']);
    }

    private function buildFinancialTrackingUpdates(array $notif, Donation $donation): array
    {
        $updates = [
            'gross_amount' => $this->parseMoneyValue($notif['gross_amount'] ?? null) ?? $donation->gross_amount ?? $donation->amount,
            'payment_type' => $notif['payment_type'] ?? $donation->payment_type,
            'midtrans_payload' => $notif,
        ];

        if (!empty($notif['settlement_time'])) {
            $updates['settlement_time'] = Carbon::parse($notif['settlement_time']);
        }

        if ($donation->isMidtransDonation() && in_array($notif['transaction_status'] ?? null, ['capture', 'settlement'], true) && $donation->net_amount === null) {
            $estimatedAmounts = $this->feeEstimator->estimate($updates['payment_type'], (int) $updates['gross_amount']);

            if ($estimatedAmounts !== null) {
                $updates = array_merge($updates, $estimatedAmounts);
            } else {
                $updates['net_amount_source'] = 'pending_reconciliation';
            }
        }

        return $updates;
    }

    /**
     * Parse monetary value from Midtrans payload.
     *
     * Midtrans sends amounts as decimal strings (e.g., "5000.00").
     * Old approach stripped non-digit chars, turning "5000.00" → "500000".
     * Now we parse as float first, then round to int.
     */
    private function parseMoneyValue(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        // Handle numeric strings with decimals (e.g., "5000.00" from Midtrans)
        if (is_numeric($value)) {
            return (int) round((float) $value);
        }

        // Fallback: strip everything except digits, minus, and decimal point
        $normalized = preg_replace('/[^\d.\-]/', '', (string) $value);

        if ($normalized === '' || $normalized === '-') {
            return null;
        }

        return (int) round((float) $normalized);
    }

    public function showStatus($donationCode)
    {
        $donation = Donation::with('program')->where('donation_code', $donationCode)->first();

        if (!$donation) {
            abort(404, 'Donasi tidak ditemukan.');
        }

        $recentDonation = Donation::where('program_donasi_id', $donation->program_donasi_id)
            ->whereIn('status', ['success', 'pending', 'failed', 'expired'])
            ->where('id', '!=', $donation->id)
            ->orderBy('status_change_at', 'desc')
            ->limit(10)
            ->get();

        // Cek apakah donasi sudah lebih dari 24 jam (untuk status failed/expired)
        $isDeletable = false;
        if (in_array($donation->status, ['failed', 'expired']) && $donation->status_change_at) {
            $isDeletable = $donation->status_change_at->addSeconds(20)->isPast();
        }

        $snapToken = null;
        if (in_array($donation->status, ['unpaid', 'pending', 'failed']) && !empty($donation->snap_token)) {
            $snapToken = $donation->snap_token;
        }

        $user = auth()->user();
        $isAdmin = $user !== null
            && array_key_exists('is_admin', $user->getAttributes())
            && (bool) $user->is_admin;

        $canViewFullPii = $user !== null && (
            $isAdmin
            || ($donation->user_id !== null && (int) $user->id === (int) $donation->user_id)
        );

        $displayPhone = $canViewFullPii
            ? $donation->donor_phone
            : $this->maskPhone((string) $donation->donor_phone);

        $displayEmail = $canViewFullPii
            ? $donation->donor_email
            : $this->maskEmail($donation->donor_email);

        return view('pages.donasi.status', compact(
            'donation',
            'recentDonation',
            'isDeletable',
            'snapToken',
            'displayPhone',
            'displayEmail'
        ));
    }

    private function maskPhone(string $phone): string
    {
        $length = strlen($phone);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return substr($phone, 0, 4) . str_repeat('*', max(0, $length - 7)) . substr($phone, -3);
    }

    private function maskEmail(?string $email): ?string
    {
        if (empty($email) || ! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $visible = substr($local, 0, min(2, strlen($local)));

        return $visible . str_repeat('*', max(3, strlen($local) - strlen($visible))) . '@' . $domain;
    }

    private function sendMetaPixelEvent($eventName, $customData, $donation, $eventId = null)
    {
        $pixelId = (string) config('services.meta.pixel_id');
        $accessToken = (string) config('services.meta.access_token');
        $apiVersion = (string) config('services.meta.api_version', 'v26.0');

        if ($pixelId === '' || $accessToken === '') {
            Log::warning('Meta Pixel ID or Access Token not configured');
            return;
        }

        // Capture request context before deferring execution after HTTP response
        $userAgent = request()->header('User-Agent');
        $ipAddress = request()->ip();
        $fbc = request()->cookie('_fbc');
        $fbp = request()->cookie('_fbp');
        $eventSourceUrl = url()->current();

        dispatch(function () use (
            $eventName,
            $customData,
            $donation,
            $eventId,
            $pixelId,
            $accessToken,
            $apiVersion,
            $userAgent,
            $ipAddress,
            $fbc,
            $fbp,
            $eventSourceUrl
        ) {
            try {
                // Build user_data with normalized E.164 (without '+') & non-null PII for higher EMQ
                $userData = [
                    'client_user_agent' => $userAgent,
                    'client_ip_address' => $ipAddress,
                ];

                $email = trim((string) ($donation->donor_email ?? ''));
                if ($email !== '') {
                    $userData['em'] = hash('sha256', strtolower($email));
                }

                $normalizedPhone = Fonnte::normalize((string) ($donation->donor_phone ?? ''));
                if ($normalizedPhone !== '') {
                    $userData['ph'] = hash('sha256', $normalizedPhone);
                }

                if ($fbc) {
                    $userData['fbc'] = $fbc;
                }

                if ($fbp) {
                    $userData['fbp'] = $fbp;
                }

                if ($donation->user_id) {
                    $userData['external_id'] = hash('sha256', (string) $donation->user_id);
                }

                $nameParts = explode(' ', trim((string) ($donation->donor_name ?? '')));
                if (! empty($nameParts[0])) {
                    $userData['fn'] = hash('sha256', strtolower($nameParts[0]));
                }

                $eventData = [
                    'event_name' => $eventName,
                    'event_time' => time(),
                    'action_source' => 'website',
                    'user_data' => $userData,
                    'custom_data' => $customData,
                    'event_source_url' => $eventSourceUrl,
                ];

                if ($eventId) {
                    $eventData['event_id'] = $eventId;
                }

                $response = Http::timeout(5)->post("https://graph.facebook.com/{$apiVersion}/{$pixelId}/events", [
                    'data' => [$eventData],
                    'access_token' => $accessToken,
                ]);

                if ($response->successful()) {
                    Log::debug("Meta Pixel: {$eventName} sent", ['emq_params' => array_keys($userData)]);
                } else {
                    Log::warning("Meta Pixel: {$eventName} failed", ['status' => $response->status()]);
                }
            } catch (Exception $e) {
                Log::error('Meta Pixel Error: ' . $e->getMessage());
            }
        })->afterResponse();
    }
}
