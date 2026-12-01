<section class="card" aria-labelledby="firebase-title">
    <div class="card-title">
        <div>
            <h2 id="firebase-title">Firebase Cloud Messaging</h2>
            <p>Push-уведомления для Android и iOS.</p>
        </div>
        <span class="status{{ $settings->push_enabled ? ' ready' : '' }}">{{ $settings->push_enabled ? 'Отправка включена' : 'Отправка выключена' }}</span>
    </div>

    <dl class="integration-diagnostics">
        <div><dt>Проект</dt><dd>{{ $firebaseProject ?? 'Не настроен' }}</dd></div>
        <div><dt>Последняя успешная проверка, UTC</dt><dd>{{ $settings->push_checked_at?->utc()->format('d.m.Y H:i') ?? 'Нет данных' }}</dd></div>
        <div><dt>Последний push, принятый FCM, UTC</dt><dd>{{ $settings->push_accepted_at?->utc()->format('d.m.Y H:i') ?? 'Нет данных' }}</dd></div>
        <div><dt>Ошибка</dt><dd>{{ $settings->push_error ? \App\Exceptions\FirebaseMessagingException::label($settings->push_error) : 'Нет данных' }}</dd></div>
    </dl>

    @can('integrations.firebase.update')
        <form class="fields integration-fields" method="post" action="{{ route('admin.integrations.firebase.update') }}" autocomplete="off">
            @csrf
            @method('PATCH')
            <label>
                JSON ключа сервисного аккаунта
                <textarea name="firebase_credentials" rows="5" maxlength="16000" spellcheck="false" autocomplete="off"></textarea>
                <small>Вставьте JSON ключа из Firebase Console → Настройки проекта → Сервисные аккаунты. Пустое поле сохраняет текущий ключ.</small>
            </label>
            <input name="push_enabled" type="hidden" value="0">
            <label class="check-label"><input name="push_enabled" type="checkbox" value="1" @checked(old('push_enabled', $settings->push_enabled))> Включить отправку push</label>
            <label>
                Пароль администратора
                <input name="admin_password" type="password" autocomplete="current-password" required>
            </label>
            <div class="form-actions"><button type="submit" class="primary">Сохранить</button></div>
        </form>
        @if ($firebaseProject)
            <form class="integration-check" method="post" action="{{ route('admin.integrations.firebase.check') }}">
                @csrf
                <button type="submit">Проверить подключение</button>
                <small>Проверка обращается к FCM без отправки push на телефон.</small>
            </form>
        @endif
    @endcan
</section>
