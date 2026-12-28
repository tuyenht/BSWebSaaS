{{--
    The search box of the documents list, in the page's own form and in the sheet's ($typed: the words as
    typed; $describedBy: the id of the line saying why they are not looked for).
--}}
<div class="sf-legal__q">
    <button type="submit" class="sf-legal__go" aria-label="{{ __('storefront.search.go') }}" title="{{ __('storefront.search.go') }}">@include('theme::partials.sf-icon', ['name' => 'search', 'size' => 20, 'stroke' => 2])</button>
    <input type="search" name="q" value="{{ $typed }}" maxlength="{{ \App\Modules\Storefront\Search\SearchText::MAX_LENGTH }}" aria-label="{{ __('storefront.legal_documents.search_label') }}"@if ($describedBy !== null) aria-describedby="{{ $describedBy }}"@endif placeholder="{{ __('storefront.legal_documents.search_example') }}" autocomplete="off" enterkeyhint="search">
</div>
