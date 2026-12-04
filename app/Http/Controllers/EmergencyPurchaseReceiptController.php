<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\EmergencyPurchase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The receipt photo of an emergency purchase. Reached by a signed link, which
 * is what the existing system is given as the receipt image reference.
 */
class EmergencyPurchaseReceiptController extends Controller
{
    public function __invoke(EmergencyPurchase $purchase): StreamedResponse
    {
        abort_unless($purchase->receipt_path && Storage::disk('local')->exists($purchase->receipt_path), 404);

        return Storage::disk('local')->response($purchase->receipt_path);
    }
}
