<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/** Where an item may sit: a row of the header, a row of the footer, the phone row, the phone menu. */
enum RowPlace: string
{
    case Header = 'header';
    case Footer = 'footer';
    case PhoneRow = 'phone_row';
    case Drawer = 'drawer';
}
