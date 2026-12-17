<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Http\Controllers\Controller;
use App\Services\Integration\ErpUserProxyClient;
use Illuminate\Http\Request;

class SectorProxyController extends Controller
{
    public function __construct(private ErpUserProxyClient $proxy) {}

    public function getSectorList(Request $request)
    {
        return $this->proxy->forwardGet($request, '/api/v1/getsectorlisturl', [], true);
    }
}
