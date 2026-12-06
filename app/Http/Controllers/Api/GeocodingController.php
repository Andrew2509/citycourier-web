<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Geocoding\GeocodingGatewayService;
use App\Services\MapService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Geocoding proxy — Photon + Nominatim (+ opsional Pelias).
 * GET /api/geocoding/search?q=...&lat=...&lng=...&limit=6
 * GET /api/geocoding/autocomplete?q=...&lat=...&lng=...&limit=6
 * GET /api/geocoding/reverse?lat=...&lng=...
 * GET /api/geocoding/details?osm_type=...&osm_id=...&lat=...&lng=...
 */
class GeocodingController extends Controller
{
    public function __construct(
        private readonly GeocodingGatewayService $gateway = new GeocodingGatewayService(),
    ) {
    }

    public function search(Request $request)
    {
        return $this->handleForwardSearch($request, autocomplete: false);
    }

    public function autocomplete(Request $request)
    {
        return $this->handleForwardSearch($request, autocomplete: true);
    }

    public function reverse(Request $request)
    {
        if (!MapService::isEnabled()) {
            return $this->disabledResponse();
        }

        $validator = Validator::make($request->all(), [
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'lat and lng are required and must be valid coordinates.',
                'errors' => $validator->errors(),
            ], 400);
        }

        $lat = (float) $request->input('lat');
        $lng = (float) $request->input('lng');

        $result = $this->gateway->reverse($lat, $lng);

        if (!empty($result['network_error'])) {
            return response()->json([
                'success' => false,
                'error_code' => 'PROVIDER_UNREACHABLE',
                'message' => 'Layanan peta sedang tidak dapat dijangkau. Periksa koneksi internet atau tentukan alamat secara manual.',
                'data' => null,
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'source' => $result['source'],
        ]);
    }

    public function details(Request $request)
    {
        if (!MapService::isEnabled()) {
            return $this->disabledResponse();
        }

        $validator = Validator::make($request->all(), [
            'osm_type' => 'nullable|string|in:n,w,r,N,W,R,node,way,relation',
            'osm_id' => 'nullable|string|max:40',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Parameter detail lokasi tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $osmType = $request->input('osm_type');
        $osmId = $request->input('osm_id');
        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lng = $request->filled('lng') ? (float) $request->input('lng') : null;

        if (($osmType === null || $osmId === null) && ($lat === null || $lng === null)) {
            return response()->json([
                'success' => false,
                'message' => 'Harap sertakan osm_type & osm_id atau pasangan koordinat lat & lng.',
            ], 400);
        }

        $result = $this->gateway->details($osmType, $osmId, $lat, $lng);

        if (!empty($result['network_error'])) {
            return response()->json([
                'success' => false,
                'error_code' => 'PROVIDER_UNREACHABLE',
                'message' => 'Layanan detail lokasi sedang tidak dapat dijangkau.',
                'data' => null,
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'source' => $result['source'],
        ]);
    }

    private function handleForwardSearch(Request $request, bool $autocomplete)
    {
        if (!MapService::isEnabled()) {
            return $this->disabledResponse();
        }

        $validator = Validator::make($request->all(), [
            'q' => 'required|string|min:2|max:250',
            'limit' => 'nullable|integer|min:1|max:15',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Query must be at least 2 characters and coordinates must be valid.',
                'errors' => $validator->errors(),
            ], 400);
        }

        $query = (string) $request->input('q', '');
        $limit = min(max((int) $request->input('limit', 6), 1), 15);
        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lng = $request->filled('lng') ? (float) $request->input('lng') : null;

        $result = $this->gateway->search($query, $lat, $lng, $limit, $autocomplete);

        if (!empty($result['network_error'])) {
            return response()->json([
                'success' => false,
                'error_code' => 'PROVIDER_UNREACHABLE',
                'message' => 'Layanan pencarian alamat sedang tidak dapat dijangkau. Silakan pilih titik langsung di peta.',
                'data' => [],
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'alternatives' => $result['alternatives'] ?? [],
            'source' => $result['source'],
            'normalized_query' => $result['normalized_query'],
        ]);
    }

    private function disabledResponse()
    {
        return response()->json([
            'success' => false,
            'error_code' => 'PROVIDER_DISABLED',
            'message' => 'Provider Peta & Geocoding sedang dimatikan oleh Admin.',
        ], 503);
    }
}
