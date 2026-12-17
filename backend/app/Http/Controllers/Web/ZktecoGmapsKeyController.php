<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;

class ZktecoGmapsKeyController extends Controller
{
    public function __invoke(): Response
    {
        if (! defined('ZKTECO_KS_VIA_LARAVEL')) {
            define('ZKTECO_KS_VIA_LARAVEL', true);
        }

        return require base_path('public/zkteco-ks.php');
    }
}
