<?php

namespace App\Observers;

use App\Models\Correspondence;

class CorrespondenceObserver
{
    public function deleting(Correspondence $correspondence): void
    {
        $correspondence->attachments()->get()->each->delete();
        $correspondence->steps()->get()->each->delete();
    }
}
