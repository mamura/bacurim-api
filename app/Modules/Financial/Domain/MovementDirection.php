<?php

namespace App\Modules\Financial\Domain;

enum MovementDirection: string
{
    case In = 'in';
    case Out = 'out';

    public function opposite(): self
    {
        return $this === self::In ? self::Out : self::In;
    }
}
