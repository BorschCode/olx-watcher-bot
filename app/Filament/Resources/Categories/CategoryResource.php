<?php

namespace App\Filament\Resources\Categories;

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('slug')
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(255),
                Toggle::make('sync')
                    ->label('Синхронізувати '.self::infoIcon('Автоматично збирати нові оголошення по цій категорії у OLX.'))
                    ->columnSpanFull(),
                Toggle::make('show_location')
                    ->label(fn (): string => 'Показувати локацію в повідомленні '.self::infoIcon('Показувати адресу оголошення (місто, область) з даних OLX у сповіщенні в Telegram.'))
                    ->columnSpanFull(),
                Toggle::make('show_rooms')
                    ->label(fn (): string => 'Показувати кількість кімнат '.self::infoIcon('Показувати кількість кімнат у сповіщенні в Telegram.'))
                    ->columnSpanFull(),
                Toggle::make('show_square_meters')
                    ->label(fn (): string => 'Показувати площу '.self::infoIcon('Показувати загальну площу нерухомості у сповіщенні в Telegram.'))
                    ->columnSpanFull(),
                Toggle::make('show_sale_date')
                    ->label(fn (): string => 'Показувати дату продажу нерухомості '.self::infoIcon('Показувати дату, до якої оголошення є актуальним, у сповіщенні в Telegram.'))
                    ->columnSpanFull(),
                KeyValue::make('options')
                    ->keyLabel('Parameter')
                    ->valuePlaceholder('Value')
                    ->columnSpanFull(),
            ]);
    }

    protected static function infoIcon(string $tooltip): string
    {
        return '<span class="inline-block ml-1 align-middle cursor-help text-gray-500" title="'.e($tooltip).'" data-tip="'.e($tooltip).'">'
            .'<svg class="w-4 h-4 fill-current" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path d="M9.05 1.333c-2.667 0-5.333 2-5.333 5.333 0 1.167.467 2.267 1.267 3.067S2.933 11.267 2.933 12.533c0 1.267 1.067 2.333 2.333 2.333h2.667c1.267 0 2.333-1.067 2.333-2.333 0-1.267-1.067-2.333-2.333-2.333H9.05c-1.267 0-2.333 1.067-2.333 2.333 0 1.267 1.067 2.333 2.333 2.333s2.333-1.067 2.333-2.333c0-1.267-1.067-2.333-2.333-2.333H9.05c-1.267 0-2.333 1.067-2.333 2.333 0 1.267 1.067 2.333 2.333 2.333s2.333-1.067 2.333-2.333c0-1.267-1.067-2.333-2.333-2.333 0-1.266-1.067-2.333-2.333-2.333H2.933c-1.266 0-2.333-1.066-2.333-2.333 0-3.333 2.667-5.333 5.333-5.333z"/></svg>'
            .'</span>';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->searchable(),
                IconColumn::make('sync')
                    ->label(fn (): string => 'Синхронізація '.self::infoIcon('Автоматично збирати нові оголошення по цій категорії у OLX.'))
                    ->boolean()
                    ->sortable(),
                IconColumn::make('show_location')
                    ->label(fn (): string => 'Локація '.self::infoIcon('Показувати адресу оголошення (місто, область) з даних OLX у сповіщенні в Telegram.'))
                    ->boolean()
                    ->sortable(),
                IconColumn::make('show_rooms')
                    ->label(fn (): string => 'Кімнат '.self::infoIcon('Показувати кількість кімнат у сповіщенні в Telegram.'))
                    ->boolean()
                    ->sortable(),
                IconColumn::make('show_square_meters')
                    ->label(fn (): string => 'Площа '.self::infoIcon('Показувати загальну площу нерухомості у сповіщенні в Telegram.'))
                    ->boolean()
                    ->sortable(),
                IconColumn::make('show_sale_date')
                    ->label(fn (): string => 'Активне до '.self::infoIcon('Показувати дату, до якої оголошення є актуальним, у сповіщенні в Telegram.'))
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                Filter::make('sync')
                    ->label('Synced only')
                    ->query(fn (Builder $query) => $query->where('sync', true))
                    ->toggle(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCategories::route('/'),
        ];
    }
}
