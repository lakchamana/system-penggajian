<?php
declare(strict_types=1);
namespace App\Services;

use App\Domain\PrintLayout;
use Dompdf\{Dompdf,Options};

final class EmployeeSlipPdf {
    public function render(array $rows, array $officers): string {
        $print=PrintLayout::metadata('');
        $slipLogoUrl='data:image/jpeg;base64,'.base64_encode(file_get_contents(BASE_PATH.'/public/assets/mutiara-hikmah-slip.jpg'));
        ob_start();
        try {
            foreach($rows as $row)require BASE_PATH.'/app/Views/slip.php';
            $document=ob_get_contents();
        } finally { ob_end_clean(); }
        $css=file_get_contents(BASE_PATH.'/public/assets/slip.css');
        $options=new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultMediaType('print');
        $options->setChroot(BASE_PATH.'/public/assets');
        $pdf=new Dompdf($options);
        $pdf->setPaper('A4','portrait');
        $pdf->loadHtml('<!doctype html><html lang="id"><head><meta charset="utf-8"><style>'.$css.'</style></head><body class="slip-pdf">'.$document.'</body></html>','UTF-8');
        $pdf->render();
        return $pdf->output();
    }
}
