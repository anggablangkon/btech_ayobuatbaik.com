<?php

namespace Tests\Feature;

use App\Models\Donation;
use App\Models\KategoriDonasi;
use App\Models\PenggalangDana;
use App\Models\ProgramDonasi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DonationSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.midtrans.serverKey' => 'test-midtrans-server-key',
            'services.fonnte.token' => null,
            'services.meta.access_token' => null,
        ]);
        Http::fake();
    }

    private function createProgram(string $status = 'active'): ProgramDonasi
    {
        $kategori = KategoriDonasi::create([
            'name' => 'Kemanusiaan',
            'slug' => 'kemanusiaan-' . uniqid(),
            'deskripsi' => 'Bantuan kemanusiaan',
        ]);

        $penggalang = PenggalangDana::create([
            'nama' => 'Yayasan Amal',
            'tipe' => 'yayasan',
            'kontak' => '081234567890',
        ]);

        return ProgramDonasi::create([
            'title' => 'Program Donasi Aman',
            'slug' => 'program-donasi-aman-' . uniqid(),
            'kategori_id' => $kategori->id,
            'penggalang_id' => $penggalang->id,
            'target_amount' => 1000000,
            'collected_amount' => 0,
            'start_date' => now()->toDateString(),
            'status' => $status,
        ]);
    }

    private function createDonation(ProgramDonasi $program, array $overrides = []): Donation
    {
        return Donation::create(array_merge([
            'donation_code' => 'DON-20261207150000-ABCD1234',
            'program_donasi_id' => $program->id,
            'donor_name' => 'Budi Santoso',
            'donor_phone' => '081234567890',
            'donor_email' => 'budi@example.com',
            'donation_type' => 'umum',
            'amount' => 50000,
            'gross_amount' => 50000,
            'status' => 'pending',
        ], $overrides));
    }

    private function signMidtransPayload(array $payload): array
    {
        $statusCode = (string) ($payload['status_code'] ?? '200');
        $grossAmount = (string) $payload['gross_amount'];
        $orderId = (string) $payload['order_id'];
        $serverKey = (string) config('services.midtrans.serverKey');

        return array_merge($payload, [
            'status_code' => $statusCode,
            'signature_key' => hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey),
        ]);
    }

    #[Test]
    public function webhook_menolak_request_tanpa_signature_key(): void
    {
        $program = $this->createProgram();
        $donation = $this->createDonation($program);

        $response = $this->postJson('/api/midtrans/notification', [
            'order_id' => $donation->donation_code,
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
        ]);

        $response->assertStatus(400);
        $this->assertSame('pending', $donation->fresh()->status);
        $this->assertSame(0, (int) $program->fresh()->collected_amount);
    }

    #[Test]
    public function webhook_menolak_signature_key_yang_tidak_valid(): void
    {
        $program = $this->createProgram();
        $donation = $this->createDonation($program);

        $response = $this->postJson('/api/midtrans/notification', [
            'order_id' => $donation->donation_code,
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'transaction_status' => 'settlement',
            'signature_key' => str_repeat('a', 128),
        ]);

        $response->assertStatus(403);
        $this->assertSame('pending', $donation->fresh()->status);
        $this->assertSame(0, (int) $program->fresh()->collected_amount);
    }

    #[Test]
    public function webhook_menolak_jika_gross_amount_tidak_sesuai_nominal_donasi(): void
    {
        $program = $this->createProgram();
        $donation = $this->createDonation($program, ['amount' => 100000, 'gross_amount' => 100000]);

        $payload = $this->signMidtransPayload([
            'order_id' => $donation->donation_code,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'gross_amount' => '1000.00',
        ]);

        $response = $this->postJson('/api/midtrans/notification', $payload);

        $response->assertStatus(422);
        $this->assertSame('pending', $donation->fresh()->status);
        $this->assertSame(0, (int) $program->fresh()->collected_amount);
    }

    #[Test]
    public function webhook_settlement_bersifat_idempotent_dan_tidak_double_increment(): void
    {
        $program = $this->createProgram();
        $donation = $this->createDonation($program, ['amount' => 75000, 'gross_amount' => 75000]);

        $payload = $this->signMidtransPayload([
            'order_id' => $donation->donation_code,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'gross_amount' => '75000.00',
        ]);

        $this->postJson('/api/midtrans/notification', $payload)->assertOk();
        $this->postJson('/api/midtrans/notification', $payload)->assertOk();

        $this->assertSame('success', $donation->fresh()->status);
        $this->assertSame(75000, (int) $program->fresh()->collected_amount);
    }

    #[Test]
    public function webhook_capture_challenge_tetap_pending_dan_tidak_menambah_saldo(): void
    {
        $program = $this->createProgram();
        $donation = $this->createDonation($program, ['status' => 'unpaid']);

        $payload = $this->signMidtransPayload([
            'order_id' => $donation->donation_code,
            'transaction_status' => 'capture',
            'fraud_status' => 'challenge',
            'payment_type' => 'credit_card',
            'gross_amount' => '50000.00',
        ]);

        $this->postJson('/api/midtrans/notification', $payload)->assertOk();

        $this->assertSame('pending', $donation->fresh()->status);
        $this->assertSame(0, (int) $program->fresh()->collected_amount);
    }

    #[Test]
    public function webhook_tidak_melakukan_prefix_like_match_ke_donasi_lain(): void
    {
        $program = $this->createProgram();
        $donation = $this->createDonation($program, ['donation_code' => 'DON-PREFIX-1000']);

        $payload = $this->signMidtransPayload([
            'order_id' => 'DON-PREFIX-1',
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'gross_amount' => '50000.00',
        ]);

        $this->postJson('/api/midtrans/notification', $payload)->assertStatus(404);
        $this->assertSame('pending', $donation->fresh()->status);
        $this->assertSame(0, (int) $program->fresh()->collected_amount);
    }

    #[Test]
    public function store_menolak_program_nonaktif(): void
    {
        $program = $this->createProgram('closed');

        $response = $this->postJson("/api/donation/{$program->id}", [
            'donor_name' => 'Ahmad',
            'donor_phone' => '081234567890',
            'donor_email' => 'ahmad@example.com',
            'amount' => 50000,
            'donation_type' => 'umum',
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseCount('donations', 0);
    }

    #[Test]
    public function halaman_status_publik_menyamarkan_pii_untuk_guest_dan_menampilkan_penuh_untuk_pemilik(): void
    {
        $program = $this->createProgram();
        $owner = User::factory()->create()->fresh();
        $donation = $this->createDonation($program, [
            'user_id' => $owner->id,
            'donor_phone' => '081234567890',
            'donor_email' => 'donatur@example.com',
        ]);

        $guestResponse = $this->get(route('donation.status', $donation->donation_code));
        $guestResponse->assertOk();
        $guestResponse->assertDontSee('081234567890');
        $guestResponse->assertDontSee('donatur@example.com');
        $guestResponse->assertSee('0812*****890');
        $guestResponse->assertSee('do*****@example.com');

        $ownerResponse = $this->actingAs($owner)->get(route('donation.status', $donation->donation_code));
        $ownerResponse->assertOk();
        $ownerResponse->assertSee('081234567890');
        $ownerResponse->assertSee('donatur@example.com');
    }

    #[Test]
    public function capi_tidak_mengirim_request_jika_pixel_id_kosong(): void
    {
        config([
            'services.meta.pixel_id' => '',
            'services.meta.access_token' => 'test-meta-token',
        ]);

        $program = $this->createProgram();
        $donation = $this->createDonation($program);

        $payload = $this->signMidtransPayload([
            'order_id' => $donation->donation_code,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'gross_amount' => '50000.00',
        ]);

        $this->postJson('/api/midtrans/notification', $payload)->assertOk();

        Http::assertNothingSent();
    }

    #[Test]
    public function capi_menormalisasi_nomor_hp_ke_62_dan_skip_email_kosong_dengan_versi_terbaru(): void
    {
        config([
            'services.meta.pixel_id' => '1234567890',
            'services.meta.access_token' => 'test-meta-token',
            'services.meta.api_version' => 'v26.0',
        ]);

        $program = $this->createProgram();
        $donation = $this->createDonation($program, [
            'donor_phone' => '0812-3456-7890',
            'donor_email' => null,
        ]);

        $payload = $this->signMidtransPayload([
            'order_id' => $donation->donation_code,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'gross_amount' => '50000.00',
        ]);

        $this->postJson('/api/midtrans/notification', $payload)->assertOk();

        $expectedPhoneHash = hash('sha256', '6281234567890');

        Http::assertSent(function ($request) use ($expectedPhoneHash, $donation) {
            if ($request->url() !== 'https://graph.facebook.com/v26.0/1234567890/events') {
                return false;
            }

            $event = $request->data()['data'][0] ?? [];
            $userData = $event['user_data'] ?? [];

            return ($event['event_name'] ?? null) === 'Donate'
                && ($event['event_id'] ?? null) === $donation->donation_code
                && ($userData['ph'] ?? null) === $expectedPhoneHash
                && ! array_key_exists('em', $userData);
        });
    }
}
