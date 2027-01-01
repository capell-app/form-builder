<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Resources\Forms\FormResource;
use Capell\FormBuilder\Filament\Resources\Forms\Pages\ListForms;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * The forms list kit tiles as a person sees them: label => [count, link query].
 *
 * @return array<string, array{count: string, query: array<int|string, mixed>}>
 */
function formsListKitTiles(): array
{
    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => FormResource::class])->html();
    preg_match_all(
        '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
        $html,
        $matches,
        PREG_SET_ORDER,
    );
    $tiles = [];

    foreach ($matches as $match) {
        preg_match('/href="([^"]*)"/', $match[1], $href);
        parse_str((string) parse_url(html_entity_decode($href[1] ?? ''), PHP_URL_QUERY), $query);
        $tiles[html_entity_decode($match[2])] = ['count' => html_entity_decode($match[3]), 'query' => $query];
    }

    return $tiles;
}

function formWithSubmission(SubmissionStatus $status, Carbon $submittedAt): Form
{
    $form = Form::factory()->create();
    Submission::factory()->for($form)->create(['status' => $status, 'submitted_at' => $submittedAt]);

    return $form;
}

beforeEach(function (): void {
    $this->registerAndMigrateSettings(CapellAdmin::getSettingMigrations(), __DIR__ . '/../../../../../vendor/capell-app/admin/database/settings');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Cache::flush();
    Livewire::withoutLazyLoading();
    test()->actingAsAdmin();
    // A Wednesday, so "this week" started on Monday the 7th.
    $this->travelTo(Date::parse('2026-12-09 12:00:00'));
});

it('shows the submission tiles, the chart and collapsed filters above the forms list', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    Livewire::test(ListForms::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ListKitStatsWidget::class) // @phpstan-ignore method.notFound
        ->assertSeeLivewire(ListKitChartWidget::class) // @phpstan-ignore method.notFound
        ->assertSeeHtml('x-show="areFiltersOpen"');
});

it('counts forms by their submissions on the tiles, without counting spam as a submission or old spam as caught this week', function (): void {
    formWithSubmission(SubmissionStatus::New, now());
    formWithSubmission(SubmissionStatus::Read, now()->subDay());
    formWithSubmission(SubmissionStatus::Read, now()->subWeeks(2));
    formWithSubmission(SubmissionStatus::Spam, now());
    formWithSubmission(SubmissionStatus::Spam, now()->subWeeks(2));
    Form::factory()->create();

    expect(array_map(static fn (array $tile): string => $tile['count'], formsListKitTiles()))->toBe([
        __('capell-form-builder::form.list.tiles.this_week') => '2',
        __('capell-form-builder::form.list.tiles.unread') => '1',
        __('capell-form-builder::form.list.tiles.spam') => '1',
    ]);
});

it('opens the forms list showing only the forms a tile counted when its link is followed', function (string $tile): void {
    $forms = [
        'this_week' => formWithSubmission(SubmissionStatus::Read, now()),
        'unread' => formWithSubmission(SubmissionStatus::New, now()->subWeeks(3)),
        'spam' => formWithSubmission(SubmissionStatus::Spam, now()),
    ];
    $query = formsListKitTiles()[__('capell-form-builder::form.list.tiles.' . $tile)]['query'];

    expect($query)->toBe(['filters' => ['submissions' => ['value' => $tile]]]);

    Livewire::withQueryParams($query)
        ->test(ListForms::class)
        ->assertCanSeeTableRecords([$forms[$tile]])
        ->assertCanNotSeeTableRecords(array_values(array_diff_key($forms, [$tile => true])));
})->with(['this_week', 'unread', 'spam']);

it('charts daily submissions to the listed forms over the last 30 days, leaving out spam and older days', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->show_list_charts = true;
    $settings->save();

    $form = Form::factory()->create();
    Submission::factory()->for($form)->count(2)->create(['submitted_at' => now()]);
    Submission::factory()->for($form)->create(['submitted_at' => now()->subDays(3)]);
    Submission::factory()->for($form)->create(['submitted_at' => now(), 'status' => SubmissionStatus::Spam]);
    Submission::factory()->for($form)->create(['submitted_at' => now()->subDays(40)]);

    // @phpstan-ignore argument.type
    $data = FormResource::listKitChart()->resolveData(FormResource::listKitQuery());

    expect($data['labels'])->toHaveCount(30)
        ->and($data['labels'][0])->toBe('10 Nov')
        ->and($data['labels'][29])->toBe('9 Dec')
        ->and($data['series'][0]['data'][29])->toBe(2)
        ->and($data['series'][0]['data'][26])->toBe(1)
        ->and(array_sum($data['series'][0]['data']))->toBe(3);

    Livewire::test(ListKitChartWidget::class, ['resource' => FormResource::class])
        ->assertSeeText(__('capell-form-builder::form.list.chart_heading'));
});
