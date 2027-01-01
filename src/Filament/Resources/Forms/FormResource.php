<?php

declare(strict_types=1);

namespace Capell\FormBuilder\Filament\Resources\Forms;

use BackedEnum;
use Capell\Admin\Filament\Components\Forms\SiteSelect;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Support\SiteScope;
use Capell\FormBuilder\Actions\DispatchSubmissionWebhookAction;
use Capell\FormBuilder\Actions\ParseNotificationRecipientsAction;
use Capell\FormBuilder\Actions\ResolveSafeSuccessRedirectUrlAction;
use Capell\FormBuilder\Data\FormFieldData;
use Capell\FormBuilder\Enums\FormFieldConditionOperator;
use Capell\FormBuilder\Enums\FormFieldType;
use Capell\FormBuilder\Enums\SubmissionStatus;
use Capell\FormBuilder\Filament\Clusters\FormBuilderCluster;
use Capell\FormBuilder\Filament\Resources\Forms\Pages\CreateForm;
use Capell\FormBuilder\Filament\Resources\Forms\Pages\EditForm;
use Capell\FormBuilder\Filament\Resources\Forms\Pages\ListForms;
use Capell\FormBuilder\Models\Form;
use Capell\FormBuilder\Models\Submission;
use Capell\FormBuilder\Rules\ValidCalculationExpression;
use Capell\FormBuilder\Support\CalculationExpression;
use Capell\FormBuilder\Support\UploadSizeLimit;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Validation\Rules\Unique;
use Override;

final class FormResource extends Resource implements DeclaresListKit
{
    public const string SUBMISSIONS_THIS_WEEK = 'this_week';

    public const string SUBMISSIONS_UNREAD = 'unread';

    public const string SUBMISSIONS_SPAM = 'spam';

    private const int CHART_DAYS = 30;

    protected static ?string $cluster = FormBuilderCluster::class;

    protected static ?string $slug = 'forms';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ClipboardDocumentList;

    protected static ?int $navigationSort = 9;

    protected static ?string $recordTitleAttribute = 'name';

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'lg' => 2])
            ->schema([
                Section::make(__('capell-form-builder::form.admin.sections.details'))
                    ->schema([
                        SiteSelect::make('site_id')->required(),
                        TextInput::make('name')
                            ->label(__('capell-form-builder::form.admin.fields.name'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('handle')
                            ->label(__('capell-form-builder::form.admin.fields.handle'))
                            ->helperText(__('capell-form-builder::form.admin.fields.handle_help'))
                            ->required()
                            ->alphaDash()
                            ->maxLength(255)
                            ->unique(modifyRuleUsing: static fn (Unique $rule, Get $get): Unique => $rule->where('site_id', is_numeric($get('site_id')) ? (int) $get('site_id') : null)),
                        Toggle::make('is_active')
                            ->label(__('capell-form-builder::form.admin.fields.is_active'))
                            ->default(true),
                        Textarea::make('description')
                            ->label(__('capell-form-builder::form.admin.fields.description'))
                            ->helperText(__('capell-form-builder::form.admin.fields.description_help'))
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make(__('capell-form-builder::form.admin.sections.schema'))
                    ->schema([
                        Repeater::make('schema')
                            ->label(__('capell-form-builder::form.admin.fields.schema'))
                            ->schema(self::fieldSchema())
                            ->live()
                            ->defaultItems(1)
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => is_string($state['label'] ?? null) ? FormFieldData::resolveLabel($state['label']) : null)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
                Section::make(__('capell-form-builder::form.admin.sections.settings'))
                    ->schema([
                        Toggle::make('settings.store_submissions')
                            ->label(__('capell-form-builder::form.admin.fields.store_submissions'))
                            ->live()
                            ->helperText(fn (Get $get): string => self::storageConsequence($get))
                            ->default(true),
                        TextInput::make('settings.notification_email')
                            ->label(__('capell-form-builder::form.admin.fields.notification_email'))
                            ->helperText(__('capell-form-builder::form.admin.fields.notification_email_help'))
                            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                foreach (ParseNotificationRecipientsAction::run(is_string($value) ? $value : null, validOnly: false) as $address) {
                                    if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                                        $fail(__('capell-form-builder::form.admin.notification_email_invalid', ['address' => $address]));

                                        return;
                                    }
                                }
                            })
                            ->maxLength(1000),
                        Select::make('settings.visitor_email_field_key')
                            ->label(__('capell-form-builder::form.admin.fields.visitor_email_field_key'))
                            ->helperText(__('capell-form-builder::form.admin.fields.visitor_email_field_key_help'))
                            ->placeholder(__('capell-form-builder::form.admin.placeholders.visitor_email_field_key'))
                            ->options(function (Get $get): array {
                                $fields = $get('schema');
                                $options = [];

                                foreach (is_array($fields) ? $fields : [] as $field) {
                                    if (! is_array($field) || ! in_array($field['type'] ?? null, [FormFieldType::Email, FormFieldType::Email->value], true)) {
                                        continue;
                                    }

                                    $key = $field['key'] ?? null;

                                    if (! is_string($key) || $key === '') {
                                        continue;
                                    }

                                    $label = is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : $key;
                                    $options[$key] = $label . ' (' . $key . ')';
                                }

                                return $options;
                            }),
                        ...array_map(
                            static fn (string $name): Select => Select::make('settings.contact_' . $name . '_field_key')
                                ->label(__('capell-form-builder::form.admin.fields.contact_' . $name . '_field_key'))
                                ->options(function (Get $get): array {
                                    $options = [];
                                    foreach (is_array($get('schema')) ? $get('schema') : [] as $field) {
                                        if (! is_array($field) || ! in_array($field['type'] ?? null, [FormFieldType::Text, FormFieldType::Text->value], true)) {
                                            continue;
                                        }

                                        $key = $field['key'] ?? null;
                                        if (is_string($key) && $key !== '') {
                                            $label = is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : $key;
                                            $options[$key] = $label . ' (' . $key . ')';
                                        }
                                    }

                                    return $options;
                                }),
                            ['name', 'phone'],
                        ),
                        TextInput::make('settings.autoresponder_subject')
                            ->label(__('capell-form-builder::form.admin.fields.autoresponder_subject'))
                            ->maxLength(255),
                        Textarea::make('settings.autoresponder_body')
                            ->label(__('capell-form-builder::form.admin.fields.autoresponder_body'))
                            ->rows(3)
                            ->columnSpanFull(),
                        TextInput::make('settings.success_redirect_url')
                            ->label(__('capell-form-builder::form.admin.fields.success_redirect_url'))
                            ->helperText(__('capell-form-builder::form.admin.fields.success_redirect_url_help'))
                            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && trim($value) !== '' && ResolveSafeSuccessRedirectUrlAction::run($value) === null) {
                                    $fail(__('capell-form-builder::form.admin.success_redirect_url_invalid'));
                                }
                            })
                            ->maxLength(2048),
                        TextInput::make('settings.webhook_url')
                            ->label(__('capell-form-builder::form.admin.fields.webhook_url'))
                            ->helperText(__('capell-form-builder::form.admin.fields.webhook_url_help'))
                            ->url()
                            ->maxLength(2048),
                        TextInput::make('webhook_signing_secret')
                            ->label(__('capell-form-builder::form.admin.fields.webhook_signing_secret'))
                            ->helperText(__('capell-form-builder::form.admin.fields.webhook_signing_secret_help'))
                            ->readOnly()
                            ->dehydrated(false)
                            ->copyable()
                            ->visible(fn (?Form $record): bool => $record instanceof Form && $record->exists)
                            ->formatStateUsing(fn (?Form $record): ?string => $record instanceof Form && $record->exists ? DispatchSubmissionWebhookAction::signingSecret($record) : null),
                        Toggle::make('settings.collect_ip_address')
                            ->label(__('capell-form-builder::form.admin.fields.collect_ip_address'))
                            ->default(true),
                        Toggle::make('settings.collect_user_agent')
                            ->label(__('capell-form-builder::form.admin.fields.collect_user_agent'))
                            ->default(true),
                        Textarea::make('settings.success_message')
                            ->label(__('capell-form-builder::form.admin.fields.success_message'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ListKit::collapsibleFilters($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => SiteScope::applyForCurrentActor($query->with('site')))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label(__('capell-form-builder::form.admin.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('handle')
                    ->label(__('capell-form-builder::form.admin.fields.handle'))
                    ->searchable(),
                TextColumn::make('site.name')
                    ->label(__('capell-form-builder::table.site'))
                    ->toggleable(),
                TextColumn::make('submissions_count')
                    ->label(__('capell-form-builder::form.admin.fields.submissions_count'))
                    ->counts('submissions')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(__('capell-form-builder::form.admin.fields.is_active'))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('capell-form-builder::form.admin.fields.updated_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('capell-form-builder::form.admin.fields.is_active')),
                SelectFilter::make('submissions')
                    ->label(__('capell-form-builder::form.list.submissions_filter'))
                    ->options([
                        self::SUBMISSIONS_THIS_WEEK => __('capell-form-builder::form.list.submissions_options.this_week'),
                        self::SUBMISSIONS_UNREAD => __('capell-form-builder::form.list.submissions_options.unread'),
                        self::SUBMISSIONS_SPAM => __('capell-form-builder::form.list.submissions_options.spam'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => is_string($data['value'] ?? null) && $data['value'] !== ''
                        ? self::whereHasSubmissions($query, $data['value'])
                        : $query),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    #[Override]
    public static function getModel(): string
    {
        return Form::class;
    }

    /** @return Builder<Form> */
    #[Override]
    public static function listKitQuery(): Builder
    {
        /** @var Builder<Form> */
        return self::getEloquentQuery()->setEagerLoads([]);
    }

    #[Override]
    public static function listKitTiles(): array
    {
        return array_map(
            static fn (array $tile): ListKitTile => ListKitTile::make($tile[0])
                ->label(__('capell-form-builder::form.list.tiles.' . $tile[0]))
                ->icon($tile[1])
                ->color($tile[2])
                ->query(fn (Builder $query): Builder => self::whereHasSubmissions($query, $tile[0]))
                ->filters(['submissions' => ['value' => $tile[0]]]),
            [
                [self::SUBMISSIONS_THIS_WEEK, 'heroicon-o-inbox-arrow-down', 'primary'],
                [self::SUBMISSIONS_UNREAD, 'heroicon-o-inbox', 'info'],
                [self::SUBMISSIONS_SPAM, 'heroicon-o-no-symbol', 'danger'],
            ],
        );
    }

    /** Daily submissions to the listed forms over the last 30 days, leaving out spam. */
    #[Override]
    public static function listKitChart(): ListKitChart
    {
        return ListKitChart::make()
            ->heading(__('capell-form-builder::form.list.chart_heading'))
            ->data(static function (Builder $query): array {
                $start = Date::today()->subDays(self::CHART_DAYS - 1);
                /** @var array<string, int|string> $totals */
                $totals = Submission::query()
                    ->whereIn('form_id', $query->select($query->qualifyColumn('id')))
                    ->where('status', '!=', SubmissionStatus::Spam->value)
                    ->where('submitted_at', '>=', $start)
                    ->selectRaw('date(submitted_at) as day, count(*) as total')
                    ->groupBy('day')
                    ->pluck('total', 'day')
                    ->all();
                $labels = [];
                $data = [];

                for ($day = 0; $day < self::CHART_DAYS; $day++) {
                    $date = $start->copy()->addDays($day);
                    $labels[] = $date->translatedFormat('j M');
                    $data[] = (int) ($totals[$date->toDateString()] ?? 0);
                }

                return [
                    'labels' => $labels,
                    'series' => [['label' => __('capell-form-builder::form.list.chart_series'), 'data' => $data]],
                ];
            });
    }

    /**
     * Narrows forms to those with submissions of one kind: received this week (spam left
     * out), unread, or caught as spam this week. Used by both the stat tiles and the filter.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereHasSubmissions(Builder $query, string $kind): Builder
    {
        $weekStart = Date::now()->startOfWeek();

        return $query->whereHas('submissions', fn (Builder $submissions): Builder => match ($kind) {
            self::SUBMISSIONS_UNREAD => $submissions->where('status', SubmissionStatus::New->value),
            self::SUBMISSIONS_SPAM => $submissions->where('status', SubmissionStatus::Spam->value)->where('submitted_at', '>=', $weekStart),
            default => $submissions->where('status', '!=', SubmissionStatus::Spam->value)->where('submitted_at', '>=', $weekStart),
        });
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SiteScope::applyForCurrentActor(parent::getEloquentQuery());
    }

    #[Override]
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof Authenticatable && Gate::forUser($user)->allows('viewAny', Form::class);
    }

    #[Override]
    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof Authenticatable && Gate::forUser($user)->allows('viewAny', Form::class);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-form-builder::navigation.forms');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-form-builder::navigation.forms');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-form-builder::navigation.form');
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListForms::route('/'),
            'create' => CreateForm::route('/create'),
            'edit' => EditForm::route('/{record}/edit'),
        ];
    }

    /**
     * Unstored submissions only emit a transient event, so built-in delivery that
     * needs a saved submission is skipped. Name what this form would lose.
     */
    private static function storageConsequence(Get $get): string
    {
        if ($get('settings.store_submissions') !== false) {
            return (string) __('capell-form-builder::form.admin.fields.store_submissions_help');
        }

        $skipped = [];

        foreach ([
            'settings.notification_email' => 'notification_email',
            'settings.autoresponder_subject' => 'autoresponder',
            'settings.autoresponder_body' => 'autoresponder',
            'settings.webhook_url' => 'webhook',
        ] as $path => $delivery) {
            if (filled($get($path))) {
                $skipped[$delivery] = (string) __('capell-form-builder::form.admin.unstored_delivery.' . $delivery);
            }
        }

        foreach (is_array($get('schema')) ? $get('schema') : [] as $field) {
            if (is_array($field) && in_array($field['type'] ?? null, [FormFieldType::Payment, FormFieldType::Payment->value], true)) {
                $skipped['payment'] = (string) __('capell-form-builder::form.admin.unstored_delivery.payment');
            }
        }

        return $skipped === []
            ? (string) __('capell-form-builder::form.admin.fields.store_submissions_off_help')
            : (string) __('capell-form-builder::form.admin.fields.store_submissions_off_skipped', ['deliveries' => implode(', ', $skipped)]);
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    private static function fieldSchema(): array
    {
        return [
            TextInput::make('key')
                ->label(__('capell-form-builder::form.admin.fields.field_key'))
                ->helperText(__('capell-form-builder::form.admin.fields.field_key_help'))
                ->required()
                ->alphaDash()
                ->maxLength(255),
            TextInput::make('label')
                ->label(__('capell-form-builder::form.admin.fields.field_label'))
                // A label kept as a translation key is shown, and saved once edited, in the editor's words.
                ->formatStateUsing(fn (mixed $state): mixed => is_string($state) ? FormFieldData::resolveLabel($state) : $state)
                ->required()
                ->maxLength(255),
            Select::make('type')
                ->label(__('capell-form-builder::form.admin.fields.field_type'))
                ->options(FormFieldType::class)
                ->live()
                ->required()
                ->default(FormFieldType::Text->value),
            Toggle::make('required')
                ->label(__('capell-form-builder::form.admin.fields.required')),
            TextInput::make('placeholder')
                ->label(__('capell-form-builder::form.admin.fields.placeholder'))
                ->maxLength(255),
            Textarea::make('help_text')
                ->label(__('capell-form-builder::form.admin.fields.help_text'))
                ->rows(2),
            KeyValue::make('options')
                ->label(__('capell-form-builder::form.admin.fields.options'))
                ->visible(fn (Get $get): bool => $get('type') === FormFieldType::Select)
                ->columnSpanFull(),
            TextInput::make('default_value')
                ->label(__('capell-form-builder::form.admin.fields.default_value')),
            TagsInput::make('validation_rules')
                ->label(__('capell-form-builder::form.admin.fields.validation_rules'))
                ->helperText(__('capell-form-builder::form.admin.fields.validation_rules_help'))
                ->placeholder(__('capell-form-builder::form.admin.placeholders.validation_rules'))
                ->columnSpanFull(),
            TextInput::make('step_key')
                ->label(__('capell-form-builder::form.admin.fields.step_key'))
                ->maxLength(255),
            TextInput::make('calculation_expression')
                ->label(__('capell-form-builder::form.admin.fields.calculation_expression'))
                ->maxLength(CalculationExpression::MAX_LENGTH)
                ->rules([new ValidCalculationExpression])
                ->visible(fn (Get $get): bool => $get('type') === FormFieldType::Calculation)
                ->columnSpanFull(),
            TagsInput::make('accepted_file_types')
                ->label(__('capell-form-builder::form.admin.fields.accepted_file_types'))
                ->placeholder(__('capell-form-builder::form.admin.placeholders.accepted_file_types'))
                ->visible(fn (Get $get): bool => $get('type') === FormFieldType::File),
            TextInput::make('max_file_size_kilobytes')
                ->label(__('capell-form-builder::form.admin.fields.max_file_size_kilobytes'))
                ->helperText(fn (): string => (string) __('capell-form-builder::form.admin.fields.max_file_size_kilobytes_help', [
                    'max' => (string) UploadSizeLimit::kilobytes(),
                    'size' => (string) Number::fileSize(UploadSizeLimit::kilobytes() * 1024),
                ]))
                ->numeric()
                ->minValue(1)
                ->visible(fn (Get $get): bool => $get('type') === FormFieldType::File),
            TextInput::make('payment_amount_cents')
                ->label(__('capell-form-builder::form.admin.fields.payment_amount_cents'))
                ->numeric()
                ->minValue(1)
                ->visible(fn (Get $get): bool => $get('type') === FormFieldType::Payment),
            TextInput::make('payment_currency')
                ->label(__('capell-form-builder::form.admin.fields.payment_currency'))
                ->maxLength(3)
                ->visible(fn (Get $get): bool => $get('type') === FormFieldType::Payment),
            Repeater::make('visibility_conditions')
                ->defaultItems(0)
                ->label(__('capell-form-builder::form.admin.fields.visibility_conditions'))
                ->schema([
                    TextInput::make('field_key')
                        ->label(__('capell-form-builder::form.admin.fields.condition_field_key'))
                        ->helperText(__('capell-form-builder::form.admin.fields.condition_field_key_help'))
                        ->required()
                        ->alphaDash(),
                    Select::make('operator')
                        ->label(__('capell-form-builder::form.admin.fields.condition_operator'))
                        ->options(FormFieldConditionOperator::class)
                        ->required(),
                    TextInput::make('value')
                        ->label(__('capell-form-builder::form.admin.fields.condition_value')),
                ])
                ->collapsible()
                ->columnSpanFull(),
        ];
    }
}
