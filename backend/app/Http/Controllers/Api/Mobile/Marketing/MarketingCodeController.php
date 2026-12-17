<?php

namespace App\Http\Controllers\Api\Mobile\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktMarketingCodeSequence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hands the mobile marketing forms the next record code to submit with.
 *
 * Codes are `{PREFIX}-{MM}{YY}{SEQ}` — e.g. `DLR-09260007`. The sequence is
 * server-side so two field officers opening a form at the same moment cannot be
 * handed the same code, which is what a client-side "highest existing + 1" would
 * do.
 */
class MarketingCodeController extends Controller
{
    /** Dealer and existing-dealer records. */
    private const PREFIX_DEALER = 'DLR';

    /** Farm records. */
    private const PREFIX_FARM = 'FMR';

    /** Market survey records. */
    private const PREFIX_MARKET = 'MRK';

    /**
     * A closed set rather than free text, so the endpoint cannot be used to
     * allocate codes outside the three the mobile forms actually submit.
     */
    private const ALLOWED_PREFIXES = [
        self::PREFIX_DEALER,
        self::PREFIX_FARM,
        self::PREFIX_MARKET,
    ];

    /**
     * GET /api/v1/mobile/marketing/parties/next-code?prefix=DLR
     */
    public function nextPartyCode(Request $request): JsonResponse
    {
        return $this->allocate($request);
    }

    /**
     * GET /api/v1/mobile/marketing/markets/next-code?prefix=MRK
     */
    public function nextMarketCode(Request $request): JsonResponse
    {
        return $this->allocate($request);
    }

    private function allocate(Request $request): JsonResponse
    {
        $prefix = strtoupper((string) $request->query('prefix'));

        if (! in_array($prefix, self::ALLOWED_PREFIXES, true)) {
            // Mirrors the envelope the other marketing endpoints return on
            // validation failure, rather than Laravel's default shape.
            return response()->json([
                'success' => false,
                'errors' => [
                    'prefix' => [
                        'The prefix must be one of: '
                            .implode(', ', self::ALLOWED_PREFIXES).'.',
                    ],
                ],
            ], 422);
        }

        $period = now()->format('my');
        $sequence = MktMarketingCodeSequence::nextValue($prefix, $period);

        return response()->json([
            'success' => true,
            'message' => 'Code allocated.',
            'data' => [
                'code' => sprintf('%s-%s%04d', $prefix, $period, $sequence),
                'prefix' => $prefix,
                'period' => $period,
                'sequence' => $sequence,
            ],
        ]);
    }
}