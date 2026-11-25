<?php

namespace Tests\Feature;

use App\Services\V1\Pelamar\FaceRecognitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FaceRecognitionThresholdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.faceplusplus.api_key' => 'kunci-uji',
            'services.faceplusplus.api_secret' => 'rahasia-uji',
            'services.faceplusplus.api_url' => 'https://face.test',
            'services.faceplusplus.threshold' => 80.0,
        ]);
        Storage::fake('public');
        Storage::disk('public')->put('foto_profil/uji.jpg', 'isi foto');
        Http::preventStrayRequests();
    }

    private function jawabanFacepp(float $confidence): void
    {
        Http::fake([
            'face.test/facepp/v3/compare' => Http::response([
                'confidence' => $confidence,
                'thresholds' => ['1e-3' => 65.3, '1e-4' => 71.8, '1e-5' => 90.0],
                'faces1' => [['face_token' => 'a', 'face_rectangle' => ['width' => 200, 'height' => 200]]],
                'faces2' => [['face_token' => 'b', 'face_rectangle' => ['width' => 200, 'height' => 200]]],
            ]),
        ]);
    }

    public function test_ambang_80_menerima_82_walaupun_threshold_far_face_plus_lebih_tinggi(): void
    {
        $this->jawabanFacepp(82.0);

        $hasil = app(FaceRecognitionService::class)->compareFaces('foto_profil/uji.jpg', base64_encode('scan'));

        $this->assertTrue($hasil['success']);
        $this->assertEquals(80.0, $hasil['threshold']);
        $this->assertEquals(82.0, $hasil['confidence']);
    }

    public function test_ambang_80_menolak_79(): void
    {
        $this->jawabanFacepp(79.0);

        $hasil = app(FaceRecognitionService::class)->compareFaces('foto_profil/uji.jpg', base64_encode('scan'));

        $this->assertFalse($hasil['success']);
        $this->assertEquals(80.0, $hasil['threshold']);
    }
}
