<?php

namespace App\Console\Commands;

use App\Services\LoanService;
use Illuminate\Console\Command;

class ExpirePickups extends Command
{
    protected $signature = 'loans:expire-pickups';

    protected $description = 'Annule les demandes et les prêts dont le livre n\'a pas été retiré à temps (date de retrait + délai de grâce)';

    public function handle(LoanService $loans): int
    {
        $resultat = $loans->expirerRetraitsManques();
        $this->info("Demandes expirées : {$resultat['requests']} — prêts annulés (exemplaire rendu au stock) : {$resultat['loans']}");

        return self::SUCCESS;
    }
}
