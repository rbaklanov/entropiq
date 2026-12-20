<?php

return [
    'description' => 'Подписка Entropiq Premium, :period',
    'period_monthly' => '1 месяц',
    'period_yearly' => '1 год',

    'processing' => 'Оплата принята в обработку. Premium включится, как только платёжный сервис подтвердит платёж.',
    'failed' => 'Оплата не завершена, Premium не подключён. Если деньги всё же списались с карты, напишите на :email, мы вернём их или подключим Premium.',

    'auto_renew_label' => 'Я согласен на автоматические списания :amount ₽ :period согласно условиям',
    'auto_renew_period_monthly' => 'раз в месяц',
    'auto_renew_period_yearly' => 'раз в год',
    'auto_renew_offer_link' => 'публичной оферты',
    'offer_acceptance' => 'Нажимая «Оформить подписку», вы принимаете условия',
    'offer_link' => 'публичной оферты',

    'auto_renew_on' => 'Автопродление включено. :date с карты спишется :amount ₽.',
    'auto_renew_off' => 'Автопродление выключено. Premium действует до :date, затем аккаунт перейдёт на бесплатный тариф.',
    'auto_renew_soon' => 'Через несколько дней подписка продлится автоматически: :date спишется :amount ₽. Отключить автопродление можно ниже.',
    'disable_auto_renew' => 'Отключить автопродление',
    'disable_auto_renew_confirm' => 'Отключить автопродление? Новых списаний не будет, Premium сохранится до конца оплаченного периода.',
    'auto_renew_disabled' => 'Автопродление отключено. Premium действует до конца оплаченного периода.',

    'reminder_subject' => ':app: подписка скоро продлится',
    'reminder_heading' => 'Подписка Premium скоро продлится',
    'reminder_text' => ':date с вашей карты будет списано :amount ₽ за следующий период подписки Entropiq Premium.',
    'reminder_cancel' => 'Если продлевать не нужно, отключите автопродление в разделе «Настройки», «Подписка». Доступ к Premium сохранится до конца оплаченного периода.',
    'reminder_button' => 'Управление подпиской',

    'refund_alert_cancelled_subject' => ':app: заявка на возврат по платежу #:payment отменена',
    'refund_alert_cancelled_heading' => 'Возврат не выполнен',
    'refund_alert_cancelled_text' => 'Робокасса сообщила, что заявка на возврат :amount ₽ по платежу #:payment (заявка :request от :date) отменена. Платёж снова считается оплаченным, Premium у пользователя сохранён.',
    'refund_alert_cancelled_next' => 'Если возврат всё ещё нужен, выясните причину в кабинете Робокассы и создайте новую заявку командой payments:refund.',
    'refund_alert_stuck_subject' => ':app: возврат по платежу #:payment долго в обработке',
    'refund_alert_stuck_heading' => 'Возврат не завершён',
    'refund_alert_stuck_text' => 'Заявка на возврат :amount ₽ по платежу #:payment (заявка :request от :date) больше :days дней в статусе processing. Premium у пользователя сохранён до завершения возврата.',
    'refund_alert_stuck_next' => 'Проверьте заявку в кабинете Робокассы или напишите в поддержку.',
];
