@extends('admin.layout')
@section('title', 'Уведомления')

@section('content')
    @include('admin.travelgo.feedback')
    @can('notifications.create')
        <section class="card">
            <h2>Новая рассылка</h2>
            <form class="fields" method="post" action="{{ route('admin.notifications.store') }}">
                @csrf
                <div class="integration-diagnostics">
                    <label>Категория
                        <select name="category" required>
                            @foreach (['cities' => 'Города', 'routes' => 'Маршруты', 'appUpdates' => 'Обновления приложения', 'recommendations' => 'Рекомендации'] as $key => $label)
                                <option value="{{ $key }}" @selected(old('category') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Аудитория
                        <select name="audience[type]" required>
                            <option value="all" @selected(old('audience.type') === 'all')>Все пользователи</option>
                            <option value="country" @selected(old('audience.type') === 'country')>По стране</option>
                            <option value="language" @selected(old('audience.type') === 'language')>По языку</option>
                        </select>
                    </label>
                    <label>Код страны или языка
                        <input name="audience[value]" value="{{ old('audience.value') }}" maxlength="2">
                        <small>Например UA для страны или uk для языка. Для всех оставьте пустым.</small>
                    </label>
                    <label>Дата отправки, UTC
                        <input type="datetime-local" name="sendAt" value="{{ old('sendAt') }}">
                        <small>Пустое поле — отправка при следующем запуске планировщика.</small>
                    </label>
                </div>

                @foreach ($languages as $locale)
                    <details class="card" @if ($locale === 'en' || old('title.'.$locale)) open @endif>
                        <summary>{{ strtoupper($locale) }}{{ $locale === 'en' ? ' — основной текст' : '' }}</summary>
                        <label>Заголовок <input name="title[{{ $locale }}]" value="{{ old('title.'.$locale) }}" maxlength="120" @required($locale === 'en')></label>
                        <label>Текст <textarea name="body[{{ $locale }}]" rows="3" maxlength="4000" @required($locale === 'en')>{{ old('body.'.$locale) }}</textarea></label>
                    </details>
                @endforeach

                <label>Ссылка в приложении
                    <select name="link[type]">
                        <option value="">Без ссылки</option>
                        @foreach (['city' => 'Город', 'route' => 'Маршрут', 'guide' => 'Гид', 'appStore' => 'Магазин приложений'] as $key => $label)
                            <option value="{{ $key }}" @selected(old('link.type') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>ID объекта <input name="link[id]" value="{{ old('link.id') }}" maxlength="160"></label>
                <div class="form-actions"><button type="submit" class="primary">Запланировать рассылку</button></div>
            </form>
        </section>
    @endcan

    <section class="card">
        <h2>История рассылок</h2>
        <div class="table-scroll">
            <table class="catalog-table">
                <thead><tr><th scope="col">Рассылка</th><th scope="col">Аудитория</th><th scope="col">Отправка, UTC</th><th scope="col">В списке</th><th scope="col">Прочитано за 90 дней</th></tr></thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        <tr>
                            <th scope="row">{{ $campaign['title']['uk'] ?? $campaign['title']['en'] }}</th>
                            <td>{{ ['all' => 'Все', 'country' => 'Страна', 'language' => 'Язык', 'savedRoute' => 'Сохранили маршрут'][$campaign['audience']['type']] }} @if (in_array($campaign['audience']['type'], ['country', 'language'], true)) {{ $campaign['audience']['value'] }} @endif</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($campaign['sendAt'])->utc()->format('d.m.Y H:i') }} <small>{{ $campaign['completedAt'] ? 'Готово' : ($campaign['sentCount'] ? 'В обработке' : 'В очереди') }}</small></td>
                            <td>{{ $campaign['sentCount'] }}</td>
                            <td>{{ $campaign['readCount'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Рассылок пока нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.travelgo.pagination', ['pages' => $campaigns])
    </section>
@endsection
