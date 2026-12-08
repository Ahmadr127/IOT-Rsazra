<?php

namespace App\Http\Controllers;

use App\Models\UsbAgent;
use App\Services\Usb\FirmwareStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// The firmware file for USB agents. Not for browsers: the agent sends its id
// (X-Agent-Id) and token (Authorization: Bearer). The file holds no secrets,
// but it is still only handed to known agents.
class AgentFirmwareController extends Controller
{
    public function __invoke(Request $request, FirmwareStore $firmware): BinaryFileResponse
    {
        $agent = UsbAgent::query()->where('identifier', (string) $request->header('X-Agent-Id'))->first();
        $token = (string) $request->bearerToken();
        abort_unless($agent && $token !== '' && $agent->tokenMatches($token), 401);

        $current = $firmware->current();
        abort_unless($current, 404);

        return response()->download($firmware->binPath(), 'azra-esp32-generic.bin', [
            'Content-Type' => 'application/octet-stream',
            'X-Firmware-Version' => $current['version'],
            'X-Firmware-Sha256' => $current['sha256'],
        ]);
    }
}
