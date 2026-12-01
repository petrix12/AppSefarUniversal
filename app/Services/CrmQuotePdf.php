<?php
namespace App\Services;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\CrmQuotePaymentOrder;
class CrmQuotePdf
{
    public function render(array $snapshot, string $payUrl): string
    {
        return Pdf::loadView('crm.quotes.document', ['snapshot' => $snapshot, 'payUrl' => $payUrl, 'pdf' => true])
            ->setPaper('a4')->setOptions(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false,
                'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'dpi' => 96])->output();
    }

    public function receipt(CrmQuotePaymentOrder $order): string
    {
        return Pdf::loadView('crm.quotes.receipt', ['quote'=>$order->quote, 'order'=>$order])
            ->setPaper('a4')->setOptions(['defaultFont'=>'DejaVu Sans','isRemoteEnabled'=>false,'isPhpEnabled'=>false,'isJavascriptEnabled'=>false])->output();
    }
}
