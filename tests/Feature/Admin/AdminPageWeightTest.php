<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/*
 * Page weight guardrail for the heaviest admin screens. What the browser has to parse on opening a
 * screen, and walk again after every Livewire answer, grows with the HTML and the number of elements;
 * the server's own time does not show it (the posts list answers in a few queries and still sends
 * most of a megabyte). Measured 26/11/2026 on a member holding every website permission:
 * posts list, 20 rows — 817 KB, 2,878 elements; post editor — 290 KB, 1,240 elements.
 * The ceilings sit about a tenth above that: lower them when a screen gets lighter, and treat a
 * failure as a reason to look at what the change added to every row, not to raise the number.
 */

/** @return array{kb: float, elements: int} */
function adminPageWeight(string $html): array
{
    return ['kb' => round(strlen($html) / 1024, 1), 'elements' => (int) preg_match_all('/<[a-zA-Z]/', $html)];
}

beforeEach(function (): void {
    seedTenancy();
    seedHomepage(1, 'An Vinh');
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->member = User::factory()->create();

    app(Tenancy::class)->enter(1, function (): void {
        $all = Permission::query()->pluck('name')->reject(fn ($name) => str_starts_with((string) $name, 'platform.'))->values()->all();
        grantRole($this->member, 'everything', $all);

        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        ContentSection::query()->create(['key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        foreach (range(1, 25) as $i) {
            $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $this->member->id]);
            $post->translations()->create(['locale' => 'vi', 'title' => "Bài {$i}", 'slug' => "bai-{$i}", 'status' => 'draft', 'body' => ['blocks' => []]]);
            $post->assignCategories([$category->id]);
        }
    });
});

it('keeps the posts list of twenty rows within its page weight', function (): void {
    $html = (string) $this->actingAs($this->member)->get('http://a.test/admin/content?section=posts')->assertOk()->getContent();
    $weight = adminPageWeight($html);

    expect(substr_count($html, 'wire:key="entry-'))->toBe(20)
        ->and($weight['kb'])->toBeLessThanOrEqual(900.0)
        ->and($weight['elements'])->toBeLessThanOrEqual(3170);
});

it('keeps the post editor within its page weight', function (): void {
    $ulid = app(Tenancy::class)->enter(1, fn () => Entry::query()->where('type', 'post')->value('ulid'));
    $html = (string) $this->actingAs($this->member)->get("http://a.test/admin/content/{$ulid}/edit")->assertOk()->getContent();
    $weight = adminPageWeight($html);

    // the editor of a post, not a lighter page answering 200 in its place
    expect($html)->toContain('Bài ')->toContain('wire:snapshot')
        ->and($weight['kb'])->toBeGreaterThan(150.0)
        // 319.3 KB before «Ảnh chia sẻ» on the Google card, which adds its picture, line and buttons (2.5 KB);
        // 321.9 KB before the top bar's «Kết quả nhanh» (board 01), on every admin page: the drop-down, the
        // phone's full-screen search with its own list, and the rows' five glyphs drawn once for both (14.3 KB)
        // 299.8 KB since each repeated icon is drawn once (the editor's answers share one hidden copy of it)
        // 304.4 KB before board 01's other states in both lists on every admin page (the hints, «Đang tìm…»,
        // the lost answer with «Thử lại», the wait line): 310.4 KB after their icons, countdown and read-out
        // words were moved to one shared copy (2.9 KB saved); the states themselves stay drawn in each list;
        // then «Gợi ý tiêu đề & mô tả» on the Google card (board 07): its button, tip, the suggestion's two
        // fields with their keep / drop / undo buttons and the words line (5.7 KB, 20 elements, none per row): 316.1 KB;
        // 320.6 KB with the session-expired dialog of board 25 on every admin page (its second step and the line for kept text)
        // 323.8 KB with «Chưa mở được trang» (board 01) on every admin page: its title, line and two buttons
        // then the look panel's text sizes (board 01) on every admin page: the four sizes from one row, the button back
        // to the website's size and the «Theo máy» tile (5.3 KB)
        // and the support desk's channels at the end of «Hướng dẫn», on every screen that has one (1.3 KB)
        // 331.1 KB before «… đang sửa bài này» (board 07) on a saved post: its strip and the sentences its script says (1.7 KB)
        // 333.6 KB before the cards of «Văn bản» (board 07): not drawn here, but the form carries their empty fields (1.3 KB)
        // 334.9 KB before the AI writer's place in the text tab, empty where it is off (0.4 KB)
        // 335.6 KB before the side menu opens the group of the post being edited and marks its list (0.4 KB)
        // then «Website đang tạm ngưng» (board 25) on every page of a website: the box and its strip, in the words
        // of four readers (10.9 KB, 1.6 KB as sent; kept in <template>s, so not drawn until it is needed)
        // then the empty place of the payment band under the top bar, on every page of a website (1 element; 348.2 KB with it)
        // then «Màn hình đã khóa» (board 01) on every page of a website's admin: the whole box, because it must cover the page with no
        // network too: its states, words and six icons (11.6 KB, 2.9 KB as sent, none per row), and its row in the
        // user menu; 360.3 KB with both
        // then the session dialog's red line when «Tiếp tục làm việc» could not be confirmed (0.7 KB, on every admin page): 361.7 KB
        // then the words of the video preview card in the writing frame (board 06): its line's options, «Xóa» and the
        // message after a removal, carried with the frame's other words because the card is drawn in the browser
        // (0.4 KB, 362.1 KB with them, 0.4 KB left to the limit); the messages after a save come with the server's answer
        ->and($weight['kb'])->toBeLessThanOrEqual(362.5)
        // 1,367 elements before «Đang mở trang…» (board 01), on every admin page: the status line, the bar and
        // the layer with its ring, mark and three lines (9 elements, none per row); 1,396 since the repeated
        // icons are drawn once: each kept copy adds its own path to the hidden set, and the set's <svg> and <defs>;
        // 1,446 with board 01's other states in both search lists (icon, words and «Thử lại» per state, about
        // 18 elements a list, none per row); 1,466 with «Gợi ý tiêu đề & mô tả» (20 more, above); 1,494 with the
        // session-expired dialog of board 25 on every admin page: the line for kept text, «Xoá chữ và thoát», and
        // the step that asks with «Quay lại» and «Xoá và thoát» (28 elements, none per row); 1,499 with its red
        // line when «Xoá và thoát» could not reach the server (template, line, icon and words: 5 elements)
        // 10 more with the card of a page that could not be opened (two groups, title, line, buttons and icon)
        // 19 more with the look panel's text sizes (10) and its «Theo máy» tile (9)
        // 5 more with the support desk's channels at the end of «Hướng dẫn»: the heading, the list and one row per channel that is set
        // 7 more with «… đang sửa bài này» (two boxes, head, line, icon and its shared copy; none per person)
        // 3 more with the groups that turn the form off when the plan does not give the post's section
        // 56 more with «Website đang tạm ngưng» on every page of a website (above; none per row)
        // 1 more with the empty place of the payment band (above)
        // 45 more with «Màn hình đã khóa» on every page of a website's admin: the box (42), and in the user menu its
        // button, the icon and the icon's path; 1,644 with them
        // 5 more with the session dialog's red line under «Tiếp tục làm việc» (template, line, icon and words)
        ->and($weight['elements'])->toBeLessThanOrEqual(1649);
});

it('adds only a button and the hidden card to the post editor where the AI writer is on and not opened', function (): void {
    $ulid = app(Tenancy::class)->enter(1, fn () => Entry::query()->where('type', 'post')->value('ulid'));
    $page = function () use ($ulid): array {
        app()->forgetScopedInstances();
        $html = (string) $this->actingAs($this->member)->get("http://a.test/admin/content/{$ulid}/edit")->assertOk()->getContent();

        return [adminPageWeight($html), str_contains($html, 'id="entry-ai-write"')];
    };
    [$off, $none] = $page();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'bs-ai.write_post.enabled' => true]);
    aiWordsPlan(10_000);
    DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => 'ai.write_post', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
    [$on, $button] = $page();

    // the button and its icon, the icon's shared copy, and the empty post's card (icon, two lines, button), hidden
    // in a post with text (3.4 KB); the panel comes at the first press
    expect([$none, $button])->toBe([false, true])
        ->and($on['kb'] - $off['kb'])->toBeLessThanOrEqual(3.6)
        ->and($on['elements'] - $off['elements'])->toBeLessThanOrEqual(16);
});
