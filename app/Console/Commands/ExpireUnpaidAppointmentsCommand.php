<?php

namespace App\Console\Commands;

use App\Actions\Appointments\ExpireUnpaidAppointments;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('appointments:expire-unpaid')]
#[Description('Expire "pay at booking" reservations whose payment window has passed')]
class ExpireUnpaidAppointmentsCommand extends Command
{
    public function handle(ExpireUnpaidAppointments $expire): int
    {
        $count = $expire->handle();

        $this->components->info("Expired {$count} unpaid appointment(s).");

        return self::SUCCESS;
    }
}
