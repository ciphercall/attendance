<?php

namespace App\Http\Controllers\ZKTeco;

use App\Http\Controllers\Controller;
use App\Models\ZktecoRawLog;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RawLogsController extends Controller
{
    public function index(Request $request): Response
    {
        $query = ZktecoRawLog::query()->latest();

        if ($request->filled('device_sn')) {
            $query->where('device_sn', $request->string('device_sn'));
        }

        return response($query->paginate(50));
    }
}
