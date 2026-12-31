@props([
    'col' => 'main',
    'head' => false,
    'sort' => null,
])
@php
    // A cell of a shared list row, placed by its column: chk (select box), main (name + meta
    // line), st (status), au (author, from 1280 only), act (row buttons), full (one cell across
    // the row: the empty state), f1–f3 (the short fact columns of a list kind="facts"). `head` makes it a column header; `sort` (ascending, descending
    // or none) says how the list is sorted by it.
    // cat, price, stock and badge are the product list's own columns (list kind="catalog").
    // lc is a facts list's languages column (list.langs in each row; the list's `langs` sizes it): a fact
    // like f1–f3, so on the card it joins their line with «·».
    // file is the post list's column of the document library (list kind="posts", data-cols="documents").
    $cols = ['chk', 'main', 'st', 'au', 'act', 'full', 'f1', 'f2', 'f3', 'lc', 'cat', 'file', 'step', 'price', 'stock', 'badge'];
    $col = in_array($col, $cols, true) ? $col : 'main';
    $fact = in_array($col, ['f1', 'f2', 'f3', 'lc'], true);
@endphp
<div role="{{ $head ? 'columnheader' : 'cell' }}"@if ($head && $sort) aria-sort="{{ $sort }}"@endif {{ $attributes->merge(['class' => 'list-c list-c-'.$col.($fact ? ' list-c-f' : '')]) }}>{{ $slot }}</div>
