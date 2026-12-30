import { ref } from 'vue';

export type AppLocale = 'en' | 'ru';

const STORAGE_KEY = 'admin_locale';
const COOKIE_KEY = 'admin_locale';

const russianMessages: Record<string, string> = {
    // Dashboard and bookings list: pickups, returns, attention, presets.
    'Today: pickups / returns': 'Сегодня: выдачи / возвраты',
    Overdue: 'Просрочены',
    'All bookings': 'Все бронирования',
    'Pickups and returns': 'Выдачи и возвраты',
    'Who to hand a vehicle to and whom to meet.':
        'Кому выдать технику и кого встретить с возвратом.',
    Period: 'Период',
    'Today + tomorrow': 'Сегодня + завтра',
    '3 days': '3 дня',
    Week: 'Неделя',
    All: 'Все',
    'Delivery only': 'Только доставка',
    Pickups: 'Выдачи',
    Returns: 'Возвраты',
    'No pickups in this period.': 'В этот период выдач нет.',
    'No returns in this period.': 'В этот период возвратов нет.',
    Tomorrow: 'Завтра',
    Yesterday: 'Вчера',
    'Hand over': 'Выдать',
    'Take back': 'Принять',
    'Approve this booking?': 'Подтвердить это бронирование?',
    'Hand over the vehicle and start the rental?':
        'Выдать технику и начать аренду?',
    'Take the vehicle back and complete the rental?':
        'Принять технику и завершить аренду?',
    Late: 'Опаздывает',
    'Overdue returns': 'Просроченные возвраты',
    'Pickups not started': 'Выдачи не состоялись',
    'Requests waiting for an answer': 'Заявки ждут ответа',
    'Pickups soon without documents': 'Скоро выдача, нет документов',
    'Bookings without a price': 'Бронирования без цены',
    ':count min': ':count мин',
    ':count h': ':count ч',
    ':count d': ':count дн.',
    'Waiting :time': 'Ждёт :time',
    'Needs attention': 'Требуют внимания',
    'All clear: nothing is late or waiting.':
        'Всё в порядке: просрочек и ожидающих заявок нет.',
    'And :count more': 'И ещё :count',
    'Revenue in :month': 'Выручка за :month',
    'vs last month (:amount)': 'к прошлому месяцу (:amount)',
    'Average booking': 'Средний чек',
    'Bookings this month: :count': 'Бронирований в этом месяце: :count',
    today: 'сегодня',
    'Next 7 days: :percent%': 'Ближайшие 7 дней: :percent%',
    'Free today by type': 'Свободно сегодня по типам',
    Upcoming: 'Ближайшие',
    'This week': 'Неделя',
    Requests: 'Заявки',
    'Bookings view': 'Вид списка бронирований',
    'Event type': 'Тип события',
    'Pickups only': 'Только выдачи',
    'Returns only': 'Только возвраты',
    'With or without delivery': 'С доставкой и без',
    'No delivery': 'Без доставки',
    'Pickups: :count': 'Выдач: :count',
    'Returns: :count': 'Возвратов: :count',
    'Next pickup / return': 'Ближайшая выдача / возврат',
    'Website design': 'Дизайн сайта',
    'Trim badge': 'Значок комплектации',
    Bags: 'Сумки (багаж)',
    'Rear camera': 'Камера заднего вида',
    Hybrid: 'Гибрид',
    'Passport held as deposit': 'Паспорт оставлен в залог',
    'Incident amount, THB (optional)': 'Сумма инцидента, THB (необязательно)',
    'Saved separately. The rental total does not change.':
        'Сохраняется отдельно. Итоговая стоимость аренды не меняется.',
    'Save incident amount': 'Сохранить сумму инцидента',
    'Visible only to administrators with full access. Up to 2000 characters.':
        'Видна только администраторам с полным доступом. До 2000 символов.',
    'Save incident details': 'Сохранить данные инцидента',
    'Mark maintenance or breakdown': 'Отметить обслуживание или поломку',
    'Remove maintenance block': 'Удалить отметку обслуживания',
    'Save maintenance block': 'Сохранить отметку обслуживания',
    'Maintenance or breakdown note': 'Обслуживание или поломка: описание',
    'Both dates are included. Existing bookings stay visible; new conflicting bookings are blocked.':
        'Обе даты включены. Существующие брони остаются видны; новые брони на эти даты будут недоступны.',
    'Select the first and last day in the vehicle row, including occupied days. For one day, select it twice.':
        'Выберите первый и последний день в строке техники, в том числе занятые дни. Для одного дня нажмите на него дважды.',
    'Select :date for maintenance on :vehicle':
        'Выбрать :date для обслуживания :vehicle',
    'Choose the maintenance end date in the same row.':
        'Выберите последний день обслуживания в той же строке.',
    'Each rental month starts on the pickup day of the month, or the last day of a shorter month. Each month and the remaining days use their majority season. A tie uses the cheaper monthly price. The return day is excluded.':
        'Месяцы считаются от даты выдачи до того же числа следующего месяца; если его нет, до последнего дня месяца. Для каждого месяца и остатка дней выбирается сезон с наибольшим числом дней. При равенстве выбирается более дешёвый месячный тариф. День возврата не считается.',
    '1 month': '1 месяц',
    ':count months': ':count мес.',
    'Additional days': 'Дополнительные дни',
    '31-day periods': 'периодов по 31 дню',
    'Automatic calculation before override':
        'Автоматический расчёт до изменения цены',
    'Completed history': 'Завершённые (история)',
    'Completed rentals': 'Завершённые аренды',
    'Completed rentals are saved in the archive.':
        'Завершённые аренды сохраняются в архиве.',
    'Completed rentals stay in history and do not block new bookings.':
        'Завершённые аренды остаются в истории и не мешают новым бронированиям.',
    'To book dates under a completed rental, select the free cells below its bar.':
        'Чтобы создать бронь на даты под завершённой арендой, выберите свободные ячейки под её полосой.',
    'Open menu': 'Открыть меню',
    'Close menu': 'Закрыть меню',
    'Collapse sidebar': 'Свернуть меню',
    'Expand sidebar': 'Развернуть меню',
    Navigation: 'Меню',
    'Admin navigation': 'Навигация по админке',
    'Bot texts': 'Тексты бота',
    'Timeline colors': 'Цвета таймлайна',
    'Choose the status colors shown to everyone who uses the timeline.':
        'Эти цвета статусов увидят все, у кого есть доступ к таймлайну.',
    'Choose a color for :status': 'Выбрать цвет для статуса «:status»',
    'Use color :color': 'Выбрать цвет :color',
    'Any color (RGB)': 'Любой цвет (RGB)',
    'Booking details': 'Бронь',
    'Pickup date': 'Выдача',
    Return: 'Возврат',
    'Not received': 'Не получено',
    'Client comment': 'Комментарий клиента',
    'Admin note': 'Заметка администратора',
    'Loading...': 'Загрузка...',
    'Could not load the booking.': 'Не удалось загрузить бронь.',
    'Any color for :status': 'Любой цвет для :status',
    'Use six hexadecimal digits after #.':
        'Введите # и шесть символов от 0 до 9 или от A до F.',
    'Timeline colors changed. Load the current colors before saving.':
        'Цвета таймлайна изменились. Загрузите сохранённые цвета перед сохранением.',
    'Load current colors': 'Загрузить сохранённые цвета',
    'Save colors': 'Сохранить цвета',
    'Reset colors': 'Цвета по умолчанию',
    'Timeline colors saved.': 'Цвета таймлайна сохранены.',
    'Checking planned return…': 'Проверяем дату возврата…',
    'Could not check the planned return.':
        'Не удалось проверить дату возврата.',
    'Planned return': 'Плановый возврат',
    'Return time not set': 'Время возврата не указано',
    'The planned return date has not arrived. Confirm that this is an early return.':
        'Дата возврата ещё не наступила. Подтвердите досрочный возврат.',
    'History only. New rentals can use free dates.':
        'Запись из истории. Свободные даты доступны для новых аренд.',
    'Completed at': 'Завершено',
    'Exact rental times are incomplete. Booking dates are shown.':
        'Точное время аренды указано не полностью. Показаны даты из брони.',
    'Shown period is the planned rental.': 'Показан плановый период аренды.',
    'Planned rental': 'Плановый период аренды',
    'Bookings and availability': 'Брони и доступность',
    'All bookings and blocks': 'Все брони и блокировки',
    'Rental completed. This booking no longer reserves the vehicle.':
        'Аренда завершена. Эта бронь больше не занимает технику.',
    'This booking is saved in history. Dates, payments and the saved price stay unchanged.':
        'Бронь сохранена в истории. Даты, оплаты и сохранённая цена не изменились.',
    'Completed by mistake? Restore the active rental using the button above.':
        'Завершили по ошибке? Верните аренду в активные кнопкой выше.',
    'Confirm that the vehicle has been returned. It will be free for new bookings immediately. This booking will stay in history; dates, payments and the saved price stay unchanged.':
        'Подтвердите возврат техники. Техника сразу освободится для новых бронирований. Эта бронь останется в истории; даты, оплаты и сохранённая цена не изменятся.',
    'The rental will become active and reserve the vehicle for its original dates again. Availability will be checked first. Dates, payments and the saved price stay unchanged. A reason is required and saved in history.':
        'Аренда станет активной и снова займёт технику на исходные даты. Сначала будет проверена доступность. Даты, оплаты и сохранённая цена не изменятся. Укажите причину: она сохранится в истории.',
    'Choose a later return date or time to preview the extension.':
        'Выберите более позднюю дату или время возврата для расчёта продления.',
    'Loading current global calendar…': 'Загружается общий календарь…',
    'The global calendar changed. Your month edits are retained. Review them against the current state before applying.':
        'Общий календарь изменился. Ваши правки месяцев сохранены. Перед применением проверьте их с учётом текущего состояния.',
    'Review retained month edits': 'Проверить сохранённые правки месяцев',
    'Load current months and discard these edits':
        'Загрузить текущие месяцы и отменить эти правки',
    'Partly occupied. Select actual times to check availability.':
        'Часть дня занята. Выберите время, чтобы проверить доступность.',

    'Fleet load': 'Загрузка парка',
    'Busy vehicles for the next 30 days':
        'Занятые байки и машины на 30 дней вперёд',
    average: 'в среднем',
    'under 60%': 'до 60%',
    '85% and more': '85% и больше',
    'Revenue by month': 'Выручка по месяцам',
    'About how much each month brought, by the start of the rental (THB)':
        'Примерно сколько принёс каждый месяц, по дате начала аренды (THB)',
    'this month': 'этот месяц',
    'Where bookings come from': 'Откуда приходят брони',
    'Last 90 days': 'За 90 дней',
    'No bookings yet.': 'Пока нет броней.',
    'Booking entry': 'Внесение брони',
    'Entry type': 'Тип записи',
    'New reservation': 'Новое бронирование',
    'Already issued or completed rental': 'Уже выданная или завершённая аренда',
    'Reason for historical entry': 'Причина внесения прошедшей аренды',
    'The start date is already in the past, so this is recorded as an already-started rental. Choose Active if the customer still has the vehicle, or Completed if it was returned, then add a reason and tick the confirmation.':
        'Дата начала уже прошла, поэтому бронь вносится как уже начавшаяся аренда. Выберите «Активна», если байк ещё у клиента, или «Завершена», если его вернули. Затем укажите причину и поставьте галочку подтверждения.',
    'Record what actually happened. This entry does not mark a payment as received or send past reminders.':
        'Укажите фактическое состояние аренды. Эта запись не отмечает получение денег и не отправляет прошедшие напоминания.',
    'I confirm the vehicle was actually returned and this rental is finished.':
        'Подтверждаю: техника фактически возвращена, аренда завершена.',
    'I confirm the vehicle was already handed over to the customer.':
        'Подтверждаю: техника уже выдана клиенту.',
    'Extend rental': 'Продлить аренду',
    'Keep the agreed rental price and add a separate surcharge. Payments are not changed.':
        'Сохраните согласованную цену аренды и укажите отдельную доплату. Отметки об оплате не меняются.',
    'New return date': 'Новая дата возврата',
    'Agreed surcharge, THB': 'Согласованная доплата, THB',
    'Agreed surcharge': 'Согласованная доплата',
    'Previously agreed total': 'Ранее согласованный итог',
    'New rental total': 'Новый итог аренды',
    'Use suggested surcharge: :amount':
        'Использовать подсказку доплаты: :amount',
    'Enter the agreed surcharge. No automatic amount is selected.':
        'Введите согласованную доплату. Автоматическая сумма не выбрана.',
    'Added rental days: :count': 'Дополнительных дней аренды: :count',
    'Vehicle is unavailable for this extension.':
        'Техника недоступна на период продления.',
    'Extension could not be calculated.': 'Не удалось рассчитать продление.',
    'Extension preview is unavailable. Your entered values are retained.':
        'Расчёт продления недоступен. Введённые значения сохранены.',
    'The booking changed. Refresh and review the extension before saving.':
        'Бронь изменилась. Обновите данные и проверьте продление перед сохранением.',
    'Refresh and review current booking': 'Обновить и проверить текущую бронь',
    'Save extension': 'Сохранить продление',
    'Rental extensions': 'Продления аренды',
    'Previously agreed total + agreed surcharge = new rental total':
        'Ранее согласованный итог + согласованная доплата = новый итог аренды',
    'Original automatic calculation (before extensions)':
        'Исходный автоматический расчёт (до продлений)',
    'This retained calculation describes the original rental, not the extended period or new final total.':
        'В сохранённом расчёте показана исходная аренда. Продлённый период и новый итог указаны отдельно.',
    'The global calendar is incomplete or invalid. New quotes and rate changes are blocked until it is repaired.':
        'Общий календарь заполнен не полностью или содержит ошибку. Новые расчёты и изменения тарифов заблокированы до исправления.',
    'Global season calendar': 'Общий календарь сезонов',
    'Months and seasons are shared by the entire fleet. Edit them in the global calendar, not in an individual preset.':
        'Месяцы и сезоны едины для всего парка. Изменяйте их в общем календаре.',
    'Auto: not available': 'Авто: нет расчёта',
    'Auto: :total THB total': 'Авто: :total THB за весь срок',
    'Could not calculate draft prices.':
        'Не удалось рассчитать цены черновика.',
    'Activate the global calendar before saving rates.':
        'Перед сохранением тарифов активируйте общий календарь.',
    'Choose a season for each month. This one calendar applies to the entire fleet. Existing booking prices stay unchanged.':
        'Выберите сезон для каждого месяца. Один календарь применяется ко всему парку. Цены существующих броней не меняются.',
    'Review and activate this global calendar before creating new quotes or saving rates. Previous individual calendars will be retained in history.':
        'Проверьте и активируйте общий календарь перед новыми расчётами и сохранением тарифов. Прежние индивидуальные календари сохранятся в истории.',
    'Review and activate global calendar':
        'Проверить и активировать общий календарь',
    'Activate global calendar': 'Активировать общий календарь',
    'The same month calendar will apply to every preset and vehicle. Previous individual calendars are retained in history. Existing booking prices remain unchanged.':
        'Общий календарь месяцев будет действовать для каждого пресета и единицы техники. Прежние индивидуальные календари сохранятся в истории. Цены существующих броней не меняются.',
    'Previous individual calendars retained in history':
        'Прежние индивидуальные календари, сохраняемые в истории',
    'Choose a season for all twelve months.':
        'Выберите сезон для каждого из двенадцати месяцев.',
    'Pricing seasons are not configured.': 'Сезоны цен не настроены.',
    'The booking changed. Review its status before trying again.':
        'Бронь изменилась. Проверьте её статус перед повторной попыткой.',
    'Restore active rental': 'Вернуть в активную аренду',
    'Complete rental?': 'Завершить аренду?',
    'Complete only after the vehicle has been returned. Availability will be released; dates, payments and the saved price stay unchanged.':
        'Завершайте аренду после возврата техники. Техника освободится в календаре; даты, оплаты и сохранённая цена не изменятся.',
    'The planned return time has not arrived. Confirm that this is an early return.':
        'Плановое время возврата ещё не наступило. Подтвердите досрочный возврат техники.',
    'Keep rental active': 'Оставить аренду активной',
    'Confirm completion': 'Подтвердить завершение',
    'Availability will be checked again. Dates, payments and the saved price stay unchanged. A reason is required and saved in history.':
        'Доступность техники будет проверена повторно. Даты, оплаты и сохранённая цена не изменятся. Укажите причину: она сохранится в истории.',
    'Full screen': 'Во весь экран',
    'Exit full screen': 'Выйти из полноэкранного режима',
    'Season calendar: months and seasons': 'Календарь сезонов: месяцы и сезоны',
    'Choose a season, then assign it to months. Individual calendars are preserved unless you include them below. Existing bookings are not recalculated.':
        'Выберите сезон и отметьте нужные месяцы. Индивидуальные календари сохранятся, если не включить их изменение ниже. Существующие бронирования не пересчитываются.',
    'Include individual preset and vehicle calendars':
        'Изменить также индивидуальные календари пресетов и техники',
    'Off by default. Enabling replaces individual calendars with this calendar.':
        'По умолчанию выключено. Если включить, индивидуальные календари будут заменены этим календарём.',
    'Review season changes': 'Проверить изменения сезонов',
    'Apply season calendar?': 'Применить календарь сезонов?',
    'The global calendar affects future legacy quotes. Existing booking prices remain unchanged.':
        'Общий календарь влияет на будущие расчёты по прежним тарифам. Цены существующих броней не изменятся.',
    'Presets to update': 'Будет обновлено пресетов',
    'Vehicles to update': 'Будет обновлено единиц техники',
    'Individual presets preserved': 'Сохранятся индивидуальные пресеты',
    'Individual vehicles preserved':
        'Сохранятся индивидуальные календари техники',
    'Legacy vehicles included': 'Включено техники с прежним расчётом',
    'Individual calendars will be replaced.':
        'Индивидуальные календари будут заменены.',
    'Individual calendars will be preserved.':
        'Индивидуальные календари сохранятся.',
    'Apply season calendar': 'Применить календарь сезонов',
    'Season calendar saved.': 'Календарь сезонов сохранён.',
    'Pricing changed. Review the season calendar again before applying.':
        'Цены или календари изменились. Повторно проверьте изменения перед применением.',
    'Finish or discard table edits before changing seasons.':
        'Сохраните или отмените правки таблицы перед изменением сезонов.',
    'Reset changes': 'Сбросить изменения',
    Changed: 'Изменён',
    'Rental days': 'Дней аренды',
    'Average per rental day': 'В среднем за сутки аренды',
    'Vehicle photo unavailable': 'Фото техники недоступно',
    'Copy text with links': 'Скопировать текст со ссылками',
    'Could not copy. Select the text and copy it by hand.':
        'Не удалось скопировать. Выделите текст и скопируйте вручную.',
    'Card for the customer': 'Карточка для клиента',
    'Card language': 'Язык карточки',
    'Save picture': 'Сохранить картинку',
    'Save to Photos': 'Сохранить в Фото',
    'Or press and hold the picture to save it':
        'Или нажмите на картинку и удерживайте, чтобы сохранить',
    Share: 'Поделиться',
    'Sharing works on a phone; on a computer, save the picture':
        'Поделиться можно с телефона; на компьютере сохраните картинку',
    'Could not prepare the picture. Try again.':
        'Не удалось подготовить картинку. Попробуйте ещё раз.',
    'No vehicle photos added': 'Фото техники не добавлены',
    'Admin icon': 'Иконка для админки',
    'Shown in the bookings list only. Customers never see it.':
        'Показывается только в списке бронирований. Клиенты её не видят.',
    'No icon yet.': 'Иконки пока нет.',
    'Delete icon': 'Удалить иконку',
    'A new icon replaces the current one.': 'Новая иконка заменит текущую.',
    'Drop an image here or click to choose':
        'Перетащите картинку сюда или нажмите, чтобы выбрать',
    'Drop images here or click to choose':
        'Перетащите картинки сюда или нажмите, чтобы выбрать',
    'Drop a file here or click to choose':
        'Перетащите файл сюда или нажмите, чтобы выбрать',
    'You can drop several photos at once.':
        'Можно перетащить несколько фото сразу.',
    'Uploading…': 'Загрузка…',
    ':current of :total': ':current из :total',
    'Selected: :name': 'Выбрано: :name',
    'Only JPG, PNG or WebP images can be uploaded.':
        'Можно загрузить только картинки JPG, PNG или WebP.',
    'Only PDF, JPG, PNG or WebP files can be uploaded.':
        'Можно загрузить только файлы PDF, JPG, PNG или WebP.',
    'Delete this icon from the vehicle?': 'Удалить иконку у этого транспорта?',
    'Icon uploaded.': 'Иконка загружена.',
    'Icon deleted.': 'Иконка удалена.',
    'Edit mode': 'Режим редактирования',
    'Finish editing': 'Закончить редактирование',
    'Drag a row by its handle to change the order. The same order is used in the bot, on the website and in the booking form.':
        'Перетащите строку за ручку слева, чтобы изменить порядок. Этот же порядок используется в боте, на сайте и в форме брони.',
    'Drag to reorder. Arrow keys move one place.':
        'Перетащите, чтобы изменить порядок. Стрелки двигают на одно место.',
    'Move :name': 'Переместить :name',
    Order: 'Порядок',
    'Order saved.': 'Порядок сохранён.',
    'Unable to save the order.': 'Не удалось сохранить порядок.',
    'Drop an icon here or click to choose':
        'Перетащите иконку сюда или нажмите, чтобы выбрать',
    Icon: 'Иконка',
    'Unable to upload the icon.': 'Не удалось загрузить иконку.',
    'Unable to delete the icon.': 'Не удалось удалить иконку.',
    'Choose a pricing preset.': 'Выберите шаблон цен.',
    'Enter a vehicle name.': 'Введите название.',
    'Saved.': 'Сохранено.',
    'Unable to save changes.': 'Не удалось сохранить изменения.',
    'The vehicle keeps a copy of the preset prices.':
        'У байка останутся текущие цены шаблона как его собственные.',
    'Prices will be replaced by the preset prices.':
        'Цены байка будут заменены ценами шаблона.',
    'Preferred contact channel': 'Предпочтительный канал связи',
    'Verified contact': 'Контакт подтверждён',
    'Contact not verified': 'Контакт не подтверждён',
    'Booking correction': 'Правка в брони',
    'Submitted with request': 'Указан в заявке',
    'Customer profile': 'Профиль клиента',
    'Contact source not recorded': 'Источник контакта не записан',
    'Change the filters.': 'Измените фильтры.',
    'Owner exception to rental rules':
        'Исключение из правил аренды для владельца',
    'Allow an earlier start or a shorter rental. The reason is saved in audit history.':
        'Разрешить более раннее начало или короткую аренду. Причина сохранится в истории действий.',
    'Exception reason': 'Причина исключения',
    'Reject booking': 'Отклонить заявку',
    'The pending request will be rejected. A reason is required.':
        'Заявка будет отклонена. Укажите причину.',
    'Website card saved.': 'Карточка сайта сохранена.',
    'Website page saved.': 'Страница сайта сохранена.',
    'Website settings saved.': 'Настройки сайта сохранены.',
    'Vehicle specifications': 'Характеристики техники',
    'Used in website filters. Leave unknown details empty.':
        'Используются в фильтрах сайта. Неизвестные данные оставьте пустыми.',
    Brand: 'Марка',
    Colour: 'Цвет',
    'Engine capacity (cc)': 'Объём двигателя (куб. см)',
    'Engine (cc)': 'Объём (куб. см)',
    'Not specified': 'Не указано',
    Yes: 'Да',
    No: 'Нет',
    Seats: 'Количество мест',
    Transmission: 'Коробка передач',
    'Automatic transmission': 'Автоматическая',
    'Manual transmission': 'Механическая',
    'Semi-automatic transmission': 'Полуавтоматическая',
    'Compact vehicle column': 'Узкая колонка техники',
    'Restore vehicle column width': 'Обычная ширина колонки',
    'All models': 'Все модели',
    Model: 'Модель',
    'Search by name': 'Поиск по названию',
    'Search by name or model': 'Поиск по названию или модели',
    'Timeline zoom': 'Масштаб календаря',
    'Zoom out': 'Уменьшить масштаб',
    'Zoom in': 'Увеличить масштаб',
    'Reset zoom': 'Сбросить масштаб',
    'Timeline density': 'Плотность календаря',
    'Show more days': 'Показать больше дней',
    'Show fewer days': 'Показать меньше дней',
    'Reset day width': 'Обычная ширина дня',
    ':count pixels per day': ':count пикселей на день',
    'Details for :vehicle': 'Сведения: :vehicle',
    'Vehicle details': 'Сведения о технике',
    'Edit :vehicle': 'Редактировать: :vehicle',
    'Forgot password': 'Восстановление пароля',
    'Reset password': 'Задать новый пароль',
    'Please enter your new password below':
        'Введите новый пароль администратора',
    'Enter your administrator email. The reset link will arrive in your linked Telegram, not by email.':
        'Введите email администратора. Ссылка придёт в привязанный Telegram, а не на почту.',
    'Send link to Telegram': 'Отправить ссылку в Telegram',
    'The one-time link expires in 15 minutes. Use the Telegram account previously linked in Settings. If you no longer have access to it, contact the owner. Never send your password to the bot.':
        'Одноразовая ссылка действует 15 минут. Нужен Telegram, ранее привязанный в настройках. Если доступа к нему нет, обратитесь к владельцу. Никогда не отправляйте пароль боту.',
    'Or, return to': 'Или вернуться ко',
    'log in': 'входу',
    high: 'Высокий',
    middle: 'Средний',
    low: 'Низкий',
    'Prices saved.': 'Цены сохранены.',
    Currency: 'Валюта',
    'Active for operations': 'Активен для работы',
    'Publish vehicle': 'Опубликовать байк',
    'Hidden from clients.': 'Скрыт от клиентов.',
    'Activate the vehicle before publishing.':
        'Перед публикацией активируйте байк.',
    'Select an active category before publishing.':
        'Перед публикацией выберите активную категорию.',
    'Complete all 15 prices before publishing.':
        'Перед публикацией заполните все 15 тарифов.',
    'Unsaved changes. Save to apply publication and details.':
        'Есть несохранённые изменения. Сохраните данные, чтобы применить публикацию.',
    'Operational state is separate from publication and availability on selected dates.':
        'Рабочее состояние не зависит от публикации и доступности на выбранные даты.',
    'Publication changes apply when you save details.':
        'Изменение публикации применяется после сохранения данных.',
    'All requests and blocks': 'Все заявки и блокировки',
    'Booking contacts and payments': 'Контакты и платежи бронирования',
    'These contacts apply only to this booking. The customer profile and Telegram delivery address do not change.':
        'Контакты относятся только к этой брони. Профиль клиента и получатель сообщений Telegram не изменятся.',
    Prepayment: 'Предоплата',
    'Security deposit': 'Залог',
    'Required amount': 'Сумма к внесению',
    Received: 'Получено',
    'Save booking details': 'Сохранить контакты и платежи',
    'Booking details saved.': 'Контакты и платежи сохранены.',
    'Booking details changed. Reload before saving; your draft has not been applied.':
        'Другой администратор изменил данные. Обновите страницу перед сохранением; ваш черновик не применён.',
    'Changing an amount or currency clears its previous receipt mark. Save, then mark the corrected amount as received if appropriate. No automatic payment or booking confirmation.':
        'При изменении суммы или валюты прежняя отметка получения снимается. Сохраните, затем при необходимости отметьте исправленную сумму как полученную. Оплата и подтверждение брони автоматически не выполняются.',
    'Shared preset': 'Общий пресет',
    'Individual vehicle prices': 'Индивидуальные цены байка',
    'Individual prices for this vehicle': 'Индивидуальные цены этого байка',
    'Saving will update :count linked vehicles.':
        'Сохранение изменит цены у связанных байков: :count.',
    'Package totals in THB. No automatic rounding.':
        'Итоговые цены за период в THB. Без автоматического округления.',
    'New individual prices must be multiples of 50 THB; existing exact prices are preserved.':
        'Новые индивидуальные цены кратны 50 THB; ранее введённые точные значения сохраняются.',
    'Save or close the price editor before leaving this page.':
        'Перед переходом сохраните цены или закройте редактор, отменив изменения.',
    'Unable to load prices.': 'Не удалось загрузить цены.',
    'Unable to save prices.':
        'Не удалось сохранить цены. Черновик сохранён на экране.',
    'Enter positive whole prices for all enabled tariffs.':
        'Укажите положительные целые цены для всех включённых тарифов.',
    'Only this vehicle will be changed.':
        'Будут изменены цены только этого байка.',
    'Existing booking price snapshots will not change.':
        'Стоимость уже созданных бронирований не изменится.',
    'Discard unsaved prices?': 'Отменить несохранённые цены?',
    'Your unsaved price changes will be lost.':
        'Несохранённые изменения цен будут потеряны.',
    'Continue editing': 'Продолжить редактирование',
    'Discard changes': 'Отменить изменения',
    'Unavailable on requested dates': 'Недоступен на выбранные даты',
    Archive: 'Архив',
    'Fleet sections': 'Разделы техники',
    'Move to archive': 'В архив',
    'Restore vehicle': 'Восстановить',
    'Delete permanently': 'Удалить окончательно',
    'Unpublish vehicle': 'Снять с публикации',
    'This vehicle is archived': 'Техника в архиве',
    'Enter the exact vehicle name': 'Введите точное название техники',
    'The vehicle will leave the working fleet and disappear from booking. Photos, prices and history are preserved.':
        'Техника будет убрана из рабочего списка и бронирования. Фотографии, цены и история сохранятся.',
    'The vehicle will return to the fleet but remain unpublished. Check its prices and publish it when ready.':
        'Техника вернётся в рабочий список, но останется снятой с публикации. Проверьте цены и опубликуйте её, когда будете готовы.',
    'This permanently removes the vehicle, its prices and photos. This cannot be undone.':
        'Техника, её цены и фотографии будут удалены окончательно. Это действие нельзя отменить.',
    'Customers will no longer see this vehicle for new bookings. Existing bookings remain unchanged.':
        'Клиенты больше не увидят эту технику для новых бронирований. Существующие брони останутся без изменений.',
    'Archive is unavailable while bookings are unfinished. Unpublish the vehicle and complete or cancel those bookings first.':
        'Пока есть незавершённые бронирования, архив недоступен. Снимите технику с публикации и сначала завершите или отмените эти бронирования.',
    'Rental history or occupancy records are preserved. Permanent deletion is unavailable.':
        'История аренд и записи занятости сохраняются. Окончательное удаление недоступно.',
    Saved: 'Сохранено',
    'Minimum rental duration': 'Минимальный срок аренды',
    'General minimum in days': 'Общий минимум в днях',
    'Save minimum duration': 'Сохранить минимальный срок',
    'Category values override the general minimum. Leave blank to inherit. Existing bookings do not change.':
        'Значение категории заменяет общий минимум. Оставьте поле пустым, чтобы использовать общий. Существующие бронирования не изменятся.',
    Dashboard: 'Обзор',
    Timeline: 'Календарь',
    Bookings: 'Бронирования',
    Fleet: 'Техника',
    Customers: 'Клиенты',
    Platform: 'Управление',
    Settings: 'Настройки',
    'Log out': 'Выйти',
    Language: 'Язык',
    Theme: 'Тема',
    Light: 'Светлая',
    Dark: 'Тёмная',
    System: 'Системная',
    English: 'Английский',
    Russian: 'Русский',
    Operations: 'Управление арендой',
    'New booking': 'Новая бронь',
    'Pending review': 'Ожидают проверки',
    'Pickups today': 'Выдачи сегодня',
    'Active rentals': 'Активные аренды',
    'Available today': 'Свободно сегодня',
    'Current bookings': 'Текущие бронирования',
    'Pending requests and upcoming rentals.':
        'Новые заявки и ближайшие аренды.',
    'View all': 'Смотреть все',
    'No current bookings': 'Текущих бронирований нет',
    'New requests will appear here.': 'Новые заявки появятся здесь.',
    Draft: 'Черновик',
    Pending: 'Ожидает',
    Approved: 'Подтверждена',
    'Active rental': 'Активная аренда',
    Completed: 'Завершена',
    Cancelled: 'Отменена',
    'Client cancelled': 'Отменена клиентом',
    Expired: 'Истекла',
    'No-show': 'Неявка',
    Maintenance: 'Обслуживание',
    'Telegram bot': 'Telegram-бот',
    Phone: 'Телефон',
    Manual: 'Вручную',
    Website: 'Сайт',
    Profile: 'Профиль',
    Security: 'Безопасность',
    Appearance: 'Оформление',
    'Manage your profile and account settings':
        'Управление профилем и настройками аккаунта',
    Previous: 'Назад',
    Next: 'Далее',
    Back: 'Назад',
    Close: 'Закрыть',
    Cancel: 'Отмена',
    Save: 'Сохранить',
    Remove: 'Удалить',
    never: 'ни разу',
    'Hello, :name': 'Здравствуйте, :name',
    'Enter PIN': 'Введите PIN-код',
    'Wrong PIN': 'Неверный PIN',
    'PIN is turned off': 'PIN отключён',
    ':count of :total digits entered': 'Введено цифр: :count из :total',
    'The PIN was turned off after too many wrong attempts. Sign in with your password.':
        'PIN отключён после слишком многих неверных попыток. Войдите с паролем.',
    'Sign in with Face ID or a passkey': 'Войти по Face ID или ключу доступа',
    'Delete digit': 'Стереть цифру',
    'Sign in with password': 'Войти с паролем',
    'Sign in with PIN': 'Войти по PIN-коду',
    'PIN for quick sign-in': 'PIN-код для быстрого входа',
    'Unlock the admin on this device with an 8-digit PIN instead of your password. A new device always needs a full sign-in first.':
        'Открывайте админку на этом устройстве 8-значным PIN-кодом вместо пароля. На новом устройстве сначала нужен обычный вход.',
    'This device': 'Это устройство',
    'A PIN is set. You can sign in with it here.':
        'PIN установлен. На этом устройстве можно входить по нему.',
    'No PIN yet.': 'PIN ещё не установлен.',
    'Sign in with your password to set a PIN on this device.':
        'Чтобы установить PIN на этом устройстве, войдите с паролем.',
    'New PIN (8 digits)': 'Новый PIN (8 цифр)',
    'Repeat the PIN': 'Повторите PIN',
    'Save PIN': 'Сохранить PIN',
    'Change PIN': 'Сменить PIN',
    'Trusted devices': 'Доверенные устройства',
    'PIN off': 'PIN выключен',
    'Added :date · last sign-in :last':
        'Добавлено :date · последний вход: :last',
    'Remove the PIN from this device?': 'Убрать PIN с этого устройства?',
    'Remove :name from trusted devices?':
        'Убрать :name из доверенных устройств?',
    'Remove every trusted device and its PIN?':
        'Убрать все доверенные устройства и их PIN-коды?',
    'Remove all devices': 'Убрать все устройства',
    Apply: 'Применить',
    Reset: 'Сбросить',
    Search: 'Поиск',
    Active: 'Активна',
    Inactive: 'Неактивна',
    Published: 'Опубликована',
    Hidden: 'Скрыта',
    Edit: 'Редактировать',
    Delete: 'Удалить',
    Download: 'Скачать',
    Upload: 'Загрузить',
    Category: 'Категория',
    State: 'Состояние',
    Pricing: 'Цены',
    Updated: 'Обновлено',
    Source: 'Источник',
    Vehicle: 'Техника',
    Customer: 'Клиент',
    Contacts: 'Контакты',
    Documents: 'Документы',
    Notes: 'Заметки',
    Reason: 'Причина',
    From: 'С',
    To: 'По',
    Type: 'Тип',
    Name: 'Название',
    Description: 'Описание',
    'Description — English': 'Описание — английский',
    'Description — Russian': 'Описание — русский',
    'Description — Ukrainian': 'Описание — украинский',
    'The bot uses the customer language. Empty translations fall back to English. Translations are entered manually.':
        'Бот показывает описание на языке клиента. Если перевод не заполнен, используется английское описание. Переводы вводятся вручную.',
    Photo: 'Фото',
    Other: 'Другое',
    Passport: 'Паспорт',
    of: 'из',
    Pages: 'Страницы',
    'Booking pages': 'Страницы бронирований',
    Repository: 'Репозиторий',
    Documentation: 'Документация',
    'Appearance settings': 'Настройки оформления',
    'Update the appearance settings for your account':
        'Настройте оформление своего аккаунта',
    'Design style': 'Стиль оформления',
    'Choose how the admin panel looks. Every style except Classic is always dark.':
        'Выберите, как выглядит админка. Все стили, кроме классического, всегда тёмные.',
    Classic: 'Классический',
    'The original look, follows Light / Dark / System':
        'Исходный вид, следует выбору Светлая / Тёмная / Системная',
    'Midnight blue': 'Полночный синий',
    'Deep navy with indigo glow': 'Глубокий тёмно-синий с индиго-свечением',
    'Silver grey': 'Серебристо-серый',
    'Graphite and brushed silver, soft light':
        'Графит и матовое серебро, мягкий свет',
    'Black style': 'Чёрный',
    'Pure black, hairlines, warm amber details':
        'Чистый чёрный, тонкие линии, тёплые янтарные акценты',
    'This style is always dark': 'Этот стиль всегда тёмный',
    'Design & colors': 'Дизайн и цвета',
    'The look of the admin panel for your account: theme, style and fonts.':
        'Как выглядит админка в вашем аккаунте: тема, стиль и шрифты.',
    Fonts: 'Шрифты',
    'Saved in this browser, for your account only.':
        'Сохраняется в этом браузере, только для вас.',
    'Each style has its own status colors. They are shared with everyone who uses the timeline in that style.':
        'У каждого стиля свои цвета статусов. Их видят все, кто открывает таймлайн в этом стиле.',
    'in use': 'выбран',
    'Panel text': 'Текст админки',
    'Menus, tables, forms and buttons.': 'Меню, таблицы, формы и кнопки.',
    'Timeline text': 'Текст таймлайна',
    'Vehicle names and booking bars on the timeline.':
        'Названия транспорта и брони на таймлайне.',
    original: 'исходный',
    'no Cyrillic': 'без кириллицы',
    'Finance Blue': 'Финансы: синий',
    'Finance Black': 'Финансы: чёрный',
    'Finance Silver': 'Финансы: серебро',
    'Finance look: navy, neon blue and violet glass':
        'Как в финансах: тёмно-синий, неоново-синее и фиолетовое стекло',
    'Finance look: hairline grid, sharp corners, no glow':
        'Как в финансах: тонкая сетка, острые углы, без свечения',
    'Finance look: blue-grey steel, light from the top':
        'Как в финансах: сине-серая сталь, свет сверху',
    'Timeline preview': 'Превью таймлайна',
    Palette: 'Палитра',
    'Changes show here at once. Colors apply to the timeline after saving; style and fonts right away.':
        'Изменения видны здесь сразу. Цвета попадут на таймлайн после сохранения, стиль и шрифты — сразу.',
    INT: 'ВНУТР',
    OFF: 'ВЫКЛ',
    'Profile settings': 'Настройки профиля',
    'Update your name and email address':
        'Измените имя и адрес электронной почты',
    'Security settings': 'Настройки безопасности',
    'Update password': 'Изменить пароль',
    'Ensure your account is using a long, random password to stay secure':
        'Используйте длинный уникальный пароль для защиты аккаунта',
    'Catalog and pricing': 'Каталог и цены',
    Categories: 'Категории',
    'Add vehicle': 'Добавить технику',
    Total: 'Всего',
    'Incomplete prices': 'Неполные цены',
    'Search fleet': 'Поиск по технике',
    'Name, catalog or inventory code':
        'Название, код каталога или инвентарный код',
    'Vehicle type': 'Тип техники',
    'All types': 'Все типы',
    'All categories': 'Все категории',
    'Active state': 'Статус активности',
    'Any state': 'Любое состояние',
    Visibility: 'Видимость',
    'Any visibility': 'Любая видимость',
    'Pricing completeness': 'Заполненность цен',
    'Any pricing': 'Любые цены',
    'Complete prices': 'Цены заполнены',
    'Reset filters': 'Сбросить фильтры',
    'No vehicles found': 'Техника не найдена',
    History: 'История',
    Actions: 'Действия',
    Uncategorized: 'Без категории',
    scooter: 'Скутер',
    car: 'Автомобиль',
    'Photos count': ':count фото',
    ':count photos': ':count фото',
    'The timeline range cannot exceed 186 days.':
        'Период календаря не может превышать 186 дней.',
    'Schedule settings': 'Параметры расписания',
    'Collapse filters': 'Свернуть',
    'Expand filters': 'Развернуть',
    'Other period': 'Другой период',
    'Hide vehicle details': 'Скрыть категории и инвентарные коды',
    'Show vehicle details': 'Показать категории и инвентарные коды',
    ':count days': ':count дней',
    bookings: 'бронирований',
    'Edit vehicle': 'Редактировать технику',
    'Fleet pages': 'Страницы каталога',
    'Catalog details': 'Данные каталога',
    'Catalog code': 'Код каталога',
    'Generated when left empty':
        'Создаётся автоматически, если оставить пустым',
    'Stable technical code for imports and integrations.':
        'Постоянный технический код для импорта и интеграций.',
    'e.g. Toyota Yaris Automatic': 'например, Toyota Yaris Automatic',
    'e.g. Honda Click 160 ABS Black': 'например, Honda Click 160 ABS Black',
    Manage: 'Управлять',
    'No category': 'Без категории',
    'Groups vehicles in the bot and client catalog.':
        'Группирует технику в боте и клиентском каталоге.',
    inactive: 'неактивна',
    'Inventory code': 'Инвентарный код',
    'e.g. SC-017 or CAR-05': 'например, SC-017 или CAR-05',
    'Unique code of this physical vehicle.':
        'Уникальный код этой физической единицы техники.',
    Year: 'Год',
    'Sort order': 'Порядок сортировки',
    'Lower values appear first.': 'Меньшие значения отображаются первыми.',
    'Pricing profile': 'Профиль цен',
    'Bot label': 'Метка для бота',
    'Bot icon': 'Иконка в боте',
    'Optional emoji; selected automatically when empty.':
        'Необязательный эмодзи; если оставить пустым, выберется автоматически.',
    'Customer-facing content': 'Контент для клиентов',
    'Short customer-facing description of the vehicle and its condition.':
        'Краткое описание техники и её состояния для клиента.',
    Characteristics: 'Характеристики',
    'e.g. Automatic, 5 seats, air conditioning, fuel type':
        'например, автомат, 5 мест, кондиционер, тип топлива',
    'e.g. 160 cc, ABS, 2 seats, helmet included':
        'например, 160 куб. см, ABS, 2 места, шлем включён',
    'Availability controls': 'Доступность',
    'Available to operations.': 'Доступна для работы в админке.',
    'Visible for booking': 'Доступна для бронирования',
    'Published to client channels.': 'Показывается клиентам.',
    'Save details': 'Сохранить данные',
    'Create vehicle': 'Создать технику',
    Media: 'Медиа',
    Photos: 'Фотографии',
    'Uploaded: :count': 'Загружено: :count',
    Image: 'Изображение',
    'Alt text': 'Описание изображения',
    Primary: 'Главное',
    'Move up': 'Переместить выше',
    'Move down': 'Переместить ниже',
    'Set as primary': 'Сделать главным',
    'Open original': 'Открыть оригинал',
    'Delete photo': 'Удалить фото',
    'No photos': 'Фотографии не загружены',
    'Save photo order': 'Сохранить порядок фото',
    'Delete this photo from the vehicle?': 'Удалить это фото техники?',
    'High season': 'Высокий сезон',
    'Middle season': 'Средний сезон',
    'Low season': 'Низкий сезон',
    '1 day': '1 день',
    '7 days': '7 дней',
    '14 days': '14 дней',
    '21 days': '21 день',
    '30+ days': '30+ дней',
    'THB package totals': 'Пакетные цены в THB',
    'Seasonal pricing': 'Сезонные цены',
    'Price generator': 'Генератор цен',
    'The 1-day tariff equals the seasonal base price. Packages from 7 days are calculated by the discount formula and rounded down to 50 THB.':
        'Тариф на 1 день равен базовой цене сезона. Пакеты от 7 дней рассчитываются по формуле скидок и округляются вниз до 50 бат.',
    'Price must be a multiple of 50 THB.': 'Цена должна быть кратна 50 бат.',
    'Base prices must be multiples of 50 THB.':
        'Базовые цены должны быть кратны 50 бат.',
    'Select a discount template.': 'Выберите шаблон скидок.',
    'Package totals in THB. Amounts are saved exactly as entered, without rounding.':
        'Итоговые цены за период в THB. Суммы сохраняются точно как введены, без округления.',
    'Price must be a positive whole number.':
        'Цена должна быть положительным целым числом.',
    'Price must be a positive whole number divisible by 50 THB.':
        'Цена должна быть положительным целым числом и кратна 50 THB.',
    'Enter a price.': 'Укажите цену.',
    'Discount template': 'Шаблон скидок',
    'Light scooters / Click': 'Лёгкие скутеры / Click',
    'Comfort scooters / Aerox': 'Комфортные скутеры / Aerox',
    Cars: 'Машины',
    'THB per day': 'THB за день',
    'Fill table': 'Заполнить таблицу',
    'Select a template and enter all three base prices.':
        'Выберите шаблон и укажите все три базовые цены.',
    'Replace the current table with calculated package prices?':
        'Заменить текущую таблицу рассчитанными пакетными ценами?',
    'Price generation failed.': 'Не удалось рассчитать цены.',
    'Price generation is unavailable.': 'Генератор цен сейчас недоступен.',
    'The generator only fills the draft table. Review the amounts and save them manually.':
        'Генератор заполняет только черновик таблицы. Проверьте суммы и сохраните их вручную.',
    'active prices': 'активно',
    Season: 'Сезон',
    'Save prices': 'Сохранить цены',
    'Saved price preview': 'Проверка сохранённых цен',
    'Start date': 'Дата начала',
    'End date': 'Дата окончания',
    Calculate: 'Рассчитать',
    'Rounded total': 'Итог с округлением',
    'Days count': ':count дн.',
    'Delivery and helmets': 'Доставка и шлемы',
    'Deliver the bike to the customer': 'Доставить байк клиенту',
    'Delivery address': 'Адрес доставки',
    'Bike availability': 'Занятость байка',
    Taken: 'Занято',
    Request: 'Заявка',
    ':count days × :amount per day': ':count дн. × :amount в сутки',
    'Hand over after that return: :moment':
        'Выдать после того возврата: :moment',
    'Take it back before that rental: :moment':
        'Вернуть до той аренды: :moment',
    'Change that booking': 'Изменить ту бронь',
    'Price preview failed.': 'Не удалось рассчитать цену.',
    'Price preview is unavailable.': 'Расчёт цены временно недоступен.',
    'Calculation rules': 'Правила расчёта',
    'Interpolation mode': 'Способ интерполяции',
    'Linear between packages': 'Линейно между пакетами',
    'Delayed discount': 'Отложенная скидка',
    'Smooth daily rate': 'Плавная цена за день',
    'Package daily rate': 'Цена дня из пакета',
    'Late discount (curve)': 'Поздняя скидка (кривая)',
    'Early discount (curve)': 'Ранняя скидка (кривая)',
    'Every extra day adds the same amount until the next package price is reached.':
        'Каждый дополнительный день добавляет одинаковую сумму, пока не будет достигнута цена следующего пакета.',
    'The first extra days cost the full package daily rate, then the price moves evenly to the next package.':
        'Первые дополнительные дни стоят по полной дневной цене пакета, затем цена равномерно идёт к следующему пакету.',
    'The price per day decreases evenly from one package daily rate to the next.':
        'Цена за день равномерно снижается от дневной цены одного пакета к дневной цене следующего.',
    'Each extra day costs the daily rate of the previous package, never more than the next package.':
        'Каждый дополнительный день стоит по дневной цене предыдущего пакета, но не дороже следующего пакета.',
    'Extra days are expensive at first and get cheaper closer to the next package.':
        'Сначала дополнительные дни дорогие, ближе к следующему пакету они дешевеют.',
    'The first extra days are cheap; the price climbs faster closer to the next package.':
        'Первые дополнительные дни дешёвые, ближе к следующему пакету цена растёт быстрее.',
    'Used only by Delayed discount.':
        'Используется только в режиме «Отложенная скидка».',
    ':amount/day': ':amount/день',
    'Rounding increment, THB': 'Шаг округления, THB',
    'Days before discount starts': 'Дней до начала скидки',
    'Cap at next package': 'Ограничивать следующим пакетом',
    'Check average daily rate': 'Проверять среднюю цену за сутки',
    'Apply monthly rate early': 'Применять месячную цену раньше',
    'Monthly rate start day': 'Месячная цена начиная с дня',
    'Package totals remain exact. Intermediate days use interpolation and the selected rounding increment. A full calendar month uses the monthly rate.':
        'Пакетные суммы сохраняются точно. Между пакетами применяется интерполяция с выбранным шагом округления. Полный календарный месяц оплачивается по месячному тарифу.',
    'Seasonal discounts and package rounding':
        'Сезонные скидки и округление пакетов',
    'The rounding increment applies to the automatic total, not the average per day.':
        'Шаг округления применяется к автоматической полной сумме, а не к средней цене за день.',
    'These increments round linked middle- and low-season packages. High-season packages are entered exactly.':
        'Эти шаги округляют пакеты среднего и низкого сезонов, рассчитанные из высокого. Пакеты высокого сезона задаются точно.',
    'Calculate middle season from high season':
        'Считать средний сезон от высокого',
    'Calculate low season from high season': 'Считать низкий сезон от высокого',
    'Rounding, THB': 'Округление, THB',
    'Discount, %': 'Скидка, %',
    'Season calendar': 'Календарь сезонов',
    'The season with most rental days applies to the whole rental. Ties use the cheaper monthly package. The return day is excluded.':
        'На всю аренду действует сезон с наибольшим числом дней. При равенстве выбирается меньшая месячная цена. День возврата не учитывается.',
    'Daily price overrides': 'Ручные цены по дням',
    'Reset season overrides': 'Сбросить ручные цены сезона',
    'Leave an override empty to use the formula. Overrides for days 30 and 31 also set calendar-month and preliminary-month rates respectively.':
        'Пустое поле означает расчёт по формуле. Ручные цены за 30 и 31 день также задают тариф календарного месяца и предварительного месячного блока соответственно.',
    'Long-period overrides are retained in this preset and its JSON export.':
        'Ручные цены для длинных периодов сохраняются в пресете и JSON-экспорте.',
    'Could not complete pricing operation.':
        'Не удалось выполнить операцию с ценами.',
    'Save :count edited presets and update their linked vehicles for future quotes?':
        'Сохранить изменённые пресеты (:count) и обновить связанные машины для будущих расчётов?',
    'Pricing presets saved.': 'Пресеты цен сохранены.',
    'Assign :preset to :count vehicles for future quotes?':
        'Назначить пресет «:preset» выбранным машинам (:count) для будущих расчётов?',
    'Fleet assignments saved.': 'Назначения пресетов сохранены.',
    'Settings file must not exceed 2 MB.':
        'Файл настроек не должен превышать 2 МБ.',
    'Import :count presets with the mappings below? Existing bookings will not change.':
        'Импортировать пресеты (:count) с указанными сопоставлениями? Существующие брони не изменятся.',
    'Import complete. Assigned: :assigned. Skipped: :skipped.':
        'Импорт завершён. Назначено: :assigned. Пропущено: :skipped.',
    'Your draft is retained. Refresh the page or preview after a conflict before trying again.':
        'Черновик сохранён. При конфликте обновите страницу или предпросмотр перед повторной попыткой.',
    'Bike group price presets': 'Пресеты цен по моделям',
    'Edit prices directly in the table': 'Редактировать цены в таблице',
    'Discard table edits': 'Отменить правки таблицы',
    'Export settings to JSON': 'Экспорт настроек в JSON',
    'Import settings from JSON': 'Импорт настроек из JSON',
    'Select a model to see its daily matrix and rental quote. Hover a package price to see its daily rate.':
        'Выберите модель для матрицы по дням и расчёта аренды. Наведите курсор на пакетную цену, чтобы увидеть цену за сутки.',
    'Bike model': 'Модель техники',
    'Calculator rules': 'Правила калькулятора',
    'Legacy calculation': 'Прежний расчёт',
    'Import preview and explicit mapping':
        'Предпросмотр импорта и сопоставление',
    'No changes have been saved. Source IDs are labels from the file. Choose real vehicles explicitly or leave them skipped. No vehicles are created.':
        'Изменения ещё не сохранены. Исходные ID взяты из файла. Явно выберите реальные машины или оставьте позиции пропущенными. Новые машины не создаются.',
    'Create new preset': 'Создать новый пресет',
    'linked vehicles': 'связанных машин',
    'Skip this vehicle': 'Пропустить эту машину',
    'Preview expires in 20 minutes. Existing preset targets keep their vehicle-type restriction and update all linked vehicles. Review every target before confirming.':
        'Предпросмотр действует 20 минут. При обновлении существующего пресета сохраняется ограничение типа техники и обновляются все связанные машины. Проверьте каждое сопоставление.',
    'Confirm import': 'Подтвердить импорт',
    'Daily prices and rental period calculator': 'Цены по дням и расчёт аренды',
    'Price preset': 'Пресет цен',
    'This preset uses legacy calculation. Enable calculator rules in Edit to use the matrix and preview. Existing vehicles are not switched automatically.':
        'Этот пресет использует прежний расчёт. Включите правила калькулятора в редакторе для матрицы и предпросмотра. Автоматического переключения машин нет.',
    'Daily prices — all seasons': 'Цены по дням: все сезоны',
    'Season / metric': 'Сезон / показатель',
    'Per day': 'За сутки',
    'Download CSV': 'Скачать CSV',
    'Calculation mode': 'Режим расчёта',
    'Calendar dates': 'Календарные даты',
    'Preliminary: days only': 'Предварительно: только дни',
    'Number of days': 'Количество дней',
    'Full calendar months plus remaining days. The return day is excluded.':
        'Полные календарные месяцы и остаток дней. День возврата не учитывается.',
    'Preliminary only: uses 31-day blocks. Enter calendar dates for an actual booking; the total can differ.':
        'Предварительная оценка с блоками по 31 дню. Для реальной брони укажите календарные даты: сумма может отличаться.',
    Average: 'В среднем',
    'calendar months / blocks': 'календарных месяцев / блоков',
    'Manual total override': 'Ручная сумма за весь период',
    'Tie: cheaper monthly package selected':
        'Равенство дней: выбрана меньшая месячная цена',
    'Current fleet and preset assignments':
        'Текущий автопарк и назначения пресетов',
    'Real fleet records only. Legacy vehicles keep their existing calculation until an explicit calculator preset assignment. Existing bookings are not recalculated.':
        'Только реальные записи автопарка. Машины с прежним расчётом сохраняют его до явного назначения нового пресета. Существующие брони не пересчитываются.',
    'Choose preset for selected vehicles': 'Пресет для выбранных машин',
    'Assign to selected vehicles': 'Назначить выбранным машинам',
    'Model / description': 'Модель / описание',
    'Select a preset': 'Выберите пресет',
    'No preset assigned': 'Пресет не назначен',
    'Fleet price sheet': 'Прайс-лист автопарка',
    'Package totals from the real fleet. Hover a price for its daily rate. Inactive or missing prices are shown as a dash.':
        'Пакетные суммы реального автопарка. Наведите курсор для цены за сутки. Неактивные и отсутствующие цены показаны прочерком.',
    'Confirm pricing changes': 'Подтвердите изменения цен',
    'Existing bookings are not recalculated. Future quotes use the saved calculation rules.':
        'Существующие брони не пересчитываются. Будущие расчёты используют сохранённые правила.',
    'Manage package prices, calculation rules and assignments to your real fleet. Save a preset before checking its daily matrix or rental quote.':
        'Настройте пакетные цены, правила расчёта и назначения реальным машинам. Сохраните пресет перед проверкой матрицы и расчётом аренды.',
    'Calculator rules are enabled explicitly': 'Новые правила включаются явно',
    'New presets use interpolation and their own rounding rules. Existing vehicles keep the legacy calculation until you explicitly assign or update a calculator preset.':
        'Новые пресеты используют интерполяцию и собственное округление. Текущие машины сохраняют прежний расчёт до явного назначения или обновления пресета с новыми правилами.',
    'Use calculator rules for future quotes':
        'Использовать правила калькулятора для будущих расчётов',
    'Legacy mode: seasonal day splitting and final rounding to 100 THB. No change to existing bookings.':
        'Прежний режим: разбивка дней по сезонам и итоговое округление до 100 THB. Существующие брони не меняются.',
    'Long-period override day': 'День для ручной цены',
    'Long-period override, THB': 'Ручная цена за период, THB',
    day: 'сутки',
    days: 'дней',
    Auto: 'Авто',
    'Save preset order?': 'Сохранить порядок пресетов?',
    'Delete unused preset :name?': 'Удалить неиспользуемый пресет «:name»?',
    'Preset details': 'Карточки пресетов',
    'Select date': 'Выберите дату',
    'Select return date': 'Выберите дату возврата',
    'Select pickup date': 'Выберите дату выдачи',
    'Previous month': 'Предыдущий месяц',
    'Next month': 'Следующий месяц',
    'Select a date': 'Выберите дату',
    Clear: 'Очистить',
    'The return day is excluded.': 'День возврата не учитывается.',
    'Clear dates': 'Очистить даты',
    'Saved calculator rules apply to this preview. Vehicles in legacy mode keep final rounding to 100 THB.':
        'Предпросмотр использует сохранённые правила калькулятора. Для машин с прежним расчётом сохраняется итоговое округление до 100 THB.',
    'Enter exact positive whole THB package totals. Intermediate days and linked seasonal prices follow the saved rounding rules.':
        'Укажите точные положительные пакетные суммы в целых THB. Промежуточные дни и связанные сезонные цены рассчитываются с сохранённым округлением.',
    Month: 'Месяц',
    'This preset changed. Refresh the page before calculating.':
        'Пресет изменился. Обновите страницу перед расчётом.',
    'Monthly package applies from day :day, except exact base-package anchors. Calendar months are calculated separately.':
        'Месячный пакет применяется с :day-го дня, кроме точных опорных пакетов. Календарные месяцы рассчитываются отдельно.',
    'Pricing presets': 'Шаблоны цен',
    'Create preset': 'Создать шаблон',
    'Create pricing preset': 'Создание шаблона цен',
    'Edit pricing preset': 'Редактирование шаблона цен',
    'Copy pricing preset': 'Копирование шаблона цен',
    'Create a separate preset with the same exact prices.':
        'Создайте отдельный шаблон с теми же точными ценами.',
    'Enter exact package totals for all seasons and rental periods.':
        'Укажите точные пакетные суммы для всех сезонов и сроков аренды.',
    'Reuse one exact 3 × 5 price matrix across multiple vehicles. Preset totals are stored as whole THB without rounding or a 50 THB step.':
        'Используйте одну точную матрицу цен 3 × 5 для нескольких единиц техники. Суммы шаблона хранятся в целых батах без округления и шага 50 бат.',
    'Booking rounding is unchanged': 'Округление бронирования не изменилось',
    'Preset package totals stay exact. The final booking quote still follows the existing 100 THB rounding rule.':
        'Пакетные суммы шаблона остаются точными. Итог бронирования по-прежнему округляется по действующему правилу до 100 бат.',
    'Changing a preset updates linked vehicles for future quotes. Existing bookings are never recalculated.':
        'Изменение шаблона обновляет связанную технику для будущих расчётов. Существующие бронирования никогда не пересчитываются.',
    'Version :version': 'Версия :version',
    ':count linked vehicles': 'Связано техники: :count',
    Copy: 'Копировать',
    'Linked vehicles': 'Связанная техника',
    'No pricing presets yet': 'Шаблонов цен пока нет',
    'Create a preset manually, then assign it from a vehicle price section.':
        'Создайте шаблон вручную, затем назначьте его в разделе цен техники.',
    ':name copy': ':name — копия',
    'Enter a preset name.': 'Введите название шаблона.',
    'Enter a positive whole THB amount.':
        'Введите положительную целую сумму в батах.',
    'Price must not exceed 100,000,000 THB.':
        'Цена не должна превышать 100 000 000 бат.',
    'The pricing preset could not be saved.':
        'Не удалось сохранить шаблон цен.',
    'This preset changed after you opened it. Your edits are still here. Refresh the preset state, review, and try again.':
        'Шаблон изменился после открытия. Ваши правки сохранены в форме. Обновите состояние шаблона, проверьте данные и повторите попытку.',
    'The pricing preset service is unavailable. Try again.':
        'Сервис шаблонов цен недоступен. Повторите попытку.',
    'Pricing preset saved.': 'Шаблон цен сохранён.',
    'Preset state refreshed. Your edited fields were not replaced.':
        'Состояние шаблона обновлено. Ваши правки в форме не заменены.',
    'Latest preset state is ready. Your edited fields are still here. Load the latest version only if you want to discard this draft.':
        'Актуальное состояние шаблона загружено. Ваши правки всё ещё в форме. Загрузите последнюю версию, только если хотите удалить этот черновик.',
    'Load latest and discard my draft':
        'Загрузить последнюю версию и удалить мой черновик',
    'Could not refresh the preset state.':
        'Не удалось обновить состояние шаблона.',
    'Preset name': 'Название шаблона',
    'Enter exact positive whole THB totals. Presets do not round and do not require multiples of 50.':
        'Укажите точные положительные целые суммы в батах. В шаблонах нет округления и требования кратности 50.',
    'Refresh preset state': 'Обновить состояние шаблона',
    'Create copy': 'Создать копию',
    'Save preset': 'Сохранить шаблон',
    'Update linked vehicles?': 'Обновить связанную технику?',
    'This preset is linked to :count vehicles. Saving will replace their current matrices for future quotes.':
        'Этот шаблон связан с :count ед. техники. Сохранение заменит их текущие матрицы для будущих расчётов.',
    'Existing bookings are not recalculated. Final booking rounding remains unchanged.':
        'Существующие бронирования не пересчитываются. Округление итоговой суммы бронирования не меняется.',
    Review: 'Вернуться к проверке',
    'Update :count vehicles': 'Обновить технику: :count',
    'Shared pricing preset': 'Общий шаблон цен',
    'Assigning a preset replaces this vehicle price matrix for future quotes. Existing bookings are not recalculated.':
        'Назначение шаблона заменяет матрицу цен этой техники для будущих расчётов. Существующие бронирования не пересчитываются.',
    'Pricing preset': 'Шаблон цен',
    'Select a pricing preset': 'Выберите шаблон цен',
    'Assign preset': 'Назначить шаблон',
    'Replace preset': 'Заменить шаблон',
    'Create a compatible preset': 'Создать подходящий шаблон',
    'Edit preset': 'Редактировать шаблон',
    'Detach to individual pricing': 'Перейти на индивидуальные цены',
    'Linked preset matrix': 'Матрица связанного шаблона',
    'This matrix is read-only here. Edit the shared preset to update all linked vehicles.':
        'Здесь матрица доступна только для чтения. Измените общий шаблон, чтобы обновить всю связанную технику.',
    'The final booking quote still follows the existing 100 THB rounding rule.':
        'Итог бронирования по-прежнему округляется по действующему правилу до 100 бат.',
    'Detach shared preset?': 'Отвязать общий шаблон?',
    'The current exact matrix will be preserved on this vehicle and become individually editable.':
        'Текущая точная матрица сохранится у этой техники и станет доступна для индивидуального редактирования.',
    'Future preset changes will no longer affect this vehicle. Existing bookings are not recalculated.':
        'Будущие изменения шаблона больше не затронут эту технику. Существующие бронирования не пересчитываются.',
    'Detach and keep current prices': 'Отвязать и сохранить текущие цены',
    'Apply shared pricing preset?': 'Применить общий шаблон цен?',
    'Apply :preset to :vehicle?': 'Применить «:preset» к «:vehicle»?',
    'The selected preset will replace the current vehicle matrix for future quotes. Existing bookings are not recalculated.':
        'Выбранный шаблон заменит текущую матрицу техники для будущих расчётов. Существующие бронирования не пересчитываются.',
    'Unsaved individual price changes will be discarded when the preset is applied.':
        'Несохранённые изменения индивидуальных цен будут удалены при применении шаблона.',
    'Apply preset': 'Применить шаблон',
    'Exact prices preserved from a detached preset may stay unchanged. Any individual price you change must be a multiple of 50 THB.':
        'Точные цены, сохранённые после отвязки шаблона, можно оставить без изменений. Любая изменённая индивидуальная цена должна быть кратна 50 бат.',
    '1d': '1 день',
    '7d': '7 дней',
    '14d': '14 дней',
    '21d': '21 день',
    month: '30+ дней',
    Days: 'Дни',
    'Daily rate': 'Цена за день',
    Subtotal: 'Подытог',
    'high season': 'высокий сезон',
    'middle season': 'средний сезон',
    'low season': 'низкий сезон',
    'New vehicle': 'Новая техника',
    'Back to fleet': 'Назад к каталогу',
    'Fleet catalog': 'Каталог техники',
    Details: 'Данные',
    Prices: 'Цены',
    'Vehicle sections': 'Разделы техники',
    'Add category': 'Добавить категорию',
    'No categories': 'Категорий пока нет',
    Vehicles: 'Техника',
    Any: 'Любой',
    published: 'опубликовано',
    vehicles: 'ед. техники',
    'Edit category': 'Редактировать категорию',
    'New category': 'Новая категория',
    'Assigned vehicles: :count': 'Назначено техники: :count',
    'Catalog grouping for vehicles': 'Группа техники в каталоге',
    Code: 'Код',
    'Any type': 'Любой тип',
    'Save category': 'Сохранить категорию',
    'Create category': 'Создать категорию',
    'Contacts and rental history': 'Контакты и история аренды',
    'With bookings': 'С бронированиями',
    'With documents': 'С документами',
    'No contact': 'Нет контактов',
    'Search customers': 'Поиск клиентов',
    'Name, phone, Telegram or email': 'Имя, телефон, Telegram или email',
    'Any documents': 'Любые документы',
    'Has documents': 'Есть документы',
    'No documents': 'Нет документов',
    'Sort customers': 'Сортировка клиентов',
    'Recently updated': 'Недавно обновлённые',
    'Recently added': 'Недавно добавленные',
    'No customers found': 'Клиенты не найдены',
    'Latest booking': 'Последняя бронь',
    'More contacts: :count': 'Ещё контактов: :count',
    'Bookings count': 'Броней: :count',
    'Customer pages': 'Страницы клиентов',
    'Delete this private document?': 'Удалить этот приватный документ?',
    'Unknown size': 'Размер неизвестен',
    'Back to customers': 'Назад к клиентам',
    primary: 'основной',
    'No contacts.': 'Контактов нет.',
    'Passport number': 'Номер паспорта',
    'Channel identities': 'Аккаунты в каналах',
    'Internal note': 'Внутренняя заметка',
    'Private documents': 'Приватные документы',
    'Driver license': 'Водительское удостоверение',
    File: 'Файл',
    'Upload document': 'Загрузить документ',
    Booking: 'Бронирование',
    'Download document': 'Скачать документ',
    'Delete document': 'Удалить документ',
    'No documents.': 'Документов нет.',
    'Booking history': 'История бронирований',
    'Total count': 'Всего: :count',
    'No bookings.': 'Бронирований нет.',
    'Rental dates': 'Даты аренды',
    'Final price': 'Итоговая цена',
    'Customer booking pages': 'Страницы бронирований клиента',
    'Availability timeline': 'Календарь доступности',
    'Fleet availability': 'Доступность техники',
    'Previous period': 'Предыдущий период',
    Today: 'Сегодня',
    'Next period': 'Следующий период',
    'All vehicles': 'Вся техника',
    'All active': 'Все активные',
    'Client-visible': 'Видимые клиентам',
    'Internal only': 'Только внутренние',
    'All records': 'Все записи',
    Occupancy: 'Занятость',
    'All blocking': 'Все блокирующие статусы',
    'Available only': 'Только свободные',
    Filter: 'Фильтр',
    Available: 'Свободно',
    'Vehicle availability': 'Доступность техники',
    'No vehicles match these filters': 'Нет техники, соответствующей фильтрам',
    'The timeline could not be loaded.': 'Не удалось загрузить календарь.',
    'Select both dates.': 'Выберите обе даты.',
    'End date must be on or after the start date.':
        'Дата окончания должна быть не раньше даты начала.',
    'The timeline range cannot exceed 93 days.':
        'Период календаря не может превышать 93 дня.',
    'Vehicles count': 'Техники: :count',
    'Fully free count': 'Полностью свободно: :count',
    'Blocks count': 'Блокировок: :count',
    'Expand calendar': 'Развернуть календарь',
    'Collapse calendar': 'Свернуть календарь',
    'Calendar range': 'Период календаря',
    'Show :count days from today': 'Показать :count дней от сегодня',
    'Show :count days': 'Показать :count дней',
    'Rental operations': 'Управление арендой',
    'Export CSV': 'Экспорт CSV',
    active: 'активные',
    all: 'все',
    archive: 'архив',
    'Results count': 'Найдено: :count',
    'Search bookings': 'Поиск бронирований',
    'ID, customer, phone or vehicle': 'ID, клиент, телефон или техника',
    Status: 'Статус',
    'All statuses': 'Все статусы',
    'All sources': 'Все источники',
    'All vehicle types': 'Все типы техники',
    'Rows per page': 'Строк на странице',
    'Rows count': ':count строк',
    'No bookings found': 'Бронирования не найдены',
    'Change the filters or create a manual booking.':
        'Измените фильтры или создайте бронь вручную.',
    Records: 'Записи',
    'Booking could not be updated.': 'Не удалось обновить бронирование.',
    'No phone': 'Нет телефона',
    Adjusted: 'Скорректировано',
    Calculated: 'Расчётная цена',
    Client: 'Клиент',
    Internal: 'Внутренняя',
    Payment: 'Оплата',
    Created: 'Создано',
    yes: 'да',
    no: 'нет',
    'Open booking': 'Открыть бронирование',
    Open: 'Открыть',
    'Approve booking': 'Подтвердить бронирование',
    Approve: 'Подтвердить',
    'Cancel booking': 'Отменить бронирование',
    'Keep booking': 'Не отменять',
    'Back to timeline': 'Назад к календарю',
    'Back to bookings': 'Назад к бронированиям',
    'Manual reservation': 'Ручное бронирование',
    'Quick booking': 'Быстрое бронирование',
    'Start selected: :vehicle, :date': 'Начало выбрано: :vehicle, :date',
    'Choose the rental end date in the same row.':
        'Выберите дату завершения аренды в той же строке.',
    'Cancel selection': 'Отменить выбор',
    'The selected range includes occupied dates.':
        'В выбранный период входят занятые даты.',
    'Select :date as rental start for :vehicle':
        'Выбрать :date как начало аренды для :vehicle',
    'Select :date as rental end for :vehicle':
        'Выбрать :date как завершение аренды для :vehicle',
    'Inactive vehicles cannot be booked.':
        'Неактивную технику нельзя забронировать.',
    'new customer': 'Новый клиент',
    'existing customer': 'Существующий клиент',
    'customer fills in': 'Клиент впишет сам',
    'The request is saved as pending without a name. Send the customer the link from the booking page: they type their name and phone there and confirm.':
        'Заявка сохранится как «Ожидает» без имени. Отправьте клиенту ссылку со страницы брони: он сам впишет имя и телефон и подтвердит.',
    'Change customer': 'Сменить клиента',
    'Name, phone or Telegram': 'Имя, телефон или Telegram',
    'Searching...': 'Поиск...',
    Retry: 'Повторить',
    'No customers found.': 'Клиенты не найдены.',
    'Full name': 'Полное имя',
    'Telegram username': 'Имя пользователя Telegram',
    Rental: 'Аренда',
    'Select vehicle': 'Выберите технику',
    internal: 'внутренняя',
    'incomplete price': 'цены не заполнены',
    'Pickup time': 'Время выдачи',
    'Return time': 'Время возврата',
    'Initial status': 'Начальный статус',
    'Customer comment': 'Комментарий клиента',
    'Payment / deposit note': 'Заметка об оплате / депозите',
    'Notes and manual price': 'Заметки и ручная цена',
    'Price preview': 'Предварительный расчёт',
    Calculating: 'Расчёт...',
    'Automatic total': 'Автоматический итог',
    'Available for these dates': 'Свободна на эти даты',
    'Dates are already occupied': 'Даты уже заняты',
    'Hide bike icons': 'Скрыть иконки байков',
    'Show bike icons': 'Показывать иконки байков',
    'Rented until :moment': 'В аренде до :moment',
    'In maintenance until :moment': 'На обслуживании до :moment',
    'In maintenance': 'На обслуживании',
    'Free now, next rental from :moment':
        'Сейчас свободен, следующая аренда с :moment',
    'Free now, nothing booked ahead': 'Сейчас свободен, впереди броней нет',
    Rentals: 'Аренды',
    'Now and upcoming': 'Сейчас и впереди',
    'No upcoming bookings.': 'Впереди броней нет.',
    Returned: 'Вернули',
    'Showing the latest :count.': 'Показаны последние :count.',
    'Change log': 'Журнал изменений',
    'Details changed': 'Изменены данные',
    'Dates changed': 'Изменены даты',
    'Vehicle changed': 'Заменён транспорт',
    'Vehicle swapped': 'Смена байка',
    'Rental extended': 'Аренда продлена',
    'Options changed by the client': 'Клиент изменил опции',
    'Internal note changed': 'Изменена внутренняя заметка',
    'Return time corrected': 'Исправлено время возврата',
    'Rental rules overridden': 'Правила аренды обойдены',
    'Another vehicle offered': 'Предложен другой транспорт',
    'Vehicle added to the group': 'Транспорт добавлен в группу',
    Payments: 'Оплаты',
    Deposit: 'Залог',
    'Passport as deposit': 'Паспорт в залог',
    'Damage or fine': 'Ущерб или штраф',
    Administrator: 'Администратор',
    'Connected service': 'Подключённый сервис',
    Unknown: 'Неизвестно',
    'It came back earlier: return at :moment':
        'Вернули раньше: возврат в :moment',
    'The return time could not be saved.':
        'Не удалось сохранить время возврата.',
    'Actually returned': 'Фактический возврат',
    'Return date': 'Дата возврата',
    'Pressed "Complete" later than the bike came back? Set the real return: the bike is free for the next rental from that moment.':
        'Нажали «Завершить» позже, чем вернули байк? Укажите настоящее время возврата: с этого момента байк свободен для следующей аренды.',
    'Return time updated.': 'Время возврата обновлено.',
    'Only a completed rental has a return time to correct.':
        'Время возврата можно поправить только у завершённой аренды.',
    'The return time cannot be in the future.':
        'Время возврата не может быть в будущем.',
    'Select a vehicle and rental dates.': 'Выберите технику и даты аренды.',
    'Set final price manually': 'Установить итоговую цену вручную',
    'Final total, THB': 'Итоговая сумма, THB',
    'Saving…': 'Сохранение…',
    'Create booking': 'Создать бронирование',
    'Price could not be calculated.': 'Не удалось рассчитать цену.',
    'Price preview is temporarily unavailable.':
        'Предварительный расчёт временно недоступен.',
    'Customer search is unavailable.': 'Поиск клиентов временно недоступен.',
    'Start rental': 'Начать аренду',
    'Customer link': 'Ссылка клиенту',
    'Link for the customer': 'Ссылка для клиента',
    'The customer opens the link, checks the booking, accepts the rental terms and confirms. Until then the vehicle stays available to others.':
        'Клиент открывает ссылку, проверяет бронь, принимает условия аренды и подтверждает. До этого техника остаётся доступной другим.',
    'Page language': 'Язык страницы',
    'Create link': 'Создать ссылку',
    Link: 'Ссылка',
    'Valid until': 'Действует до',
    'A new link replaces the previous one.':
        'Новая ссылка заменяет предыдущую.',
    'Copy the link manually.': 'Скопируйте ссылку вручную.',
    'A link can be sent only for an open pending request.':
        'Ссылку можно отправить только для открытой заявки в ожидании.',
    Complete: 'Завершить',
    Dates: 'Даты',
    Recalculate: 'Пересчитать',
    Price: 'Цена',
    'Rental details': 'Данные аренды',
    'Rental period': 'Период аренды',
    'Calendar days count': ':count календарных дн.',
    Time: 'Время',
    'Not set': 'Не указано',
    Helmets: 'Шлемы',
    Delivery: 'Доставка',
    Required: 'Нужна',
    Pickup: 'Самовывоз',
    'Rental terms': 'Условия аренды',
    'Not recorded': 'Не зафиксированы',
    Accepted: 'Приняты',
    by: 'создал',
    'Pending expires': 'Срок ожидания',
    Version: 'Версия',
    'Final total': 'Итоговая сумма',
    'Rate tier': 'Тариф',
    'Manual adjustment': 'Ручная корректировка',
    'Adjustment reason': 'Причина корректировки',
    'Previous price versions': 'Предыдущие версии цены',
    'No price snapshot.': 'Расчёт цены отсутствует.',
    'Status history': 'История статусов',
    'Edit internal note': 'Редактировать внутреннюю заметку',
    'Payment / deposit': 'Оплата / депозит',
    'Closure reason': 'Причина закрытия',
    'No notes.': 'Заметок нет.',
    'Document type': 'Тип документа',
    'Change rental dates': 'Изменить даты аренды',
    'Availability and price will be checked again before saving.':
        'Перед сохранением доступность и цена будут проверены повторно.',
    'Calculating…': 'Расчёт…',
    'Vehicle available': 'Техника свободна',
    'Dates occupied': 'Даты заняты',
    'Save dates': 'Сохранить даты',
    'Change vehicle': 'Сменить технику',
    'Only vehicles free for the same dates are shown. Dates stay unchanged.':
        'Показана только техника, свободная на те же даты. Даты не меняются.',
    'Current vehicle': 'Сейчас в брони',
    'Looking for free vehicles…': 'Ищем свободную технику…',
    'The list of free vehicles could not be loaded.':
        'Не удалось загрузить список свободной техники.',
    'No other vehicle is free for these dates.':
        'На эти даты нет другой свободной техники.',
    'Free vehicles': 'Свободная техника',
    'No price for these dates': 'Нет цены на эти даты',
    'Price after the change': 'Цена после замены',
    'Keep the current price': 'Оставить текущую цену',
    'The client pays the same amount as agreed before.':
        'Клиент платит ту же сумму, что и договаривались.',
    'Use the new vehicle price': 'Взять цену новой техники',
    'A new automatic price is calculated for the new vehicle and the same dates.':
        'Цена будет рассчитана заново по тарифам новой техники на те же даты.',
    'Vehicle changes': 'Замены техники',
    'New price accepted': 'Принята новая цена',
    'Price kept': 'Цена сохранена',
    'Booking vehicle changed.': 'Техника в брони изменена.',
    'Offer another vehicle': 'Предложить другую технику',
    'A new request is created for the same client, dates and delivery with the chosen vehicle. This closed request stays in history. Then send the client a link to confirm the new request.':
        'Будет создана новая заявка на того же клиента, те же даты и доставку с выбранной техникой. Закрытая заявка останется в истории. Затем отправьте клиенту ссылку для подтверждения новой заявки.',
    'Vehicle in the closed request': 'Техника в закрытой заявке',
    'Price in the new request': 'Цена в новой заявке',
    'Create new request': 'Создать новую заявку',
    'New request created. Send the client a link to confirm it.':
        'Новая заявка создана. Отправьте клиенту ссылку для подтверждения.',
    'Offered instead of the closed request':
        'Предложена взамен закрытой заявки',
    'New request offered': 'Предложена новая заявка',
    'Another vehicle can be offered only for a request closed as unavailable or expired.':
        'Другую технику можно предложить только для заявки, закрытой как недоступная или истёкшая.',
    'In the way on this bike': 'Мешает на этом байке',
    'Swap bike from a date': 'Сменить байк с даты',
    'Until the swap the customer rides the current bike, after it the new one. The return date stays the same; each part becomes its own booking linked to this one.':
        'До замены клиент катается на текущем байке, после — на новом. Дата возврата не меняется; каждая часть становится отдельной бронью, связанной с этой.',
    'Swap date': 'Дата замены',
    'Swap time': 'Время замены',
    'The agreed total is split by days': 'Сумма брони делится по дням',
    'new bike': 'новый байк',
    'Each part can be changed later.': 'Каждую часть можно потом поправить.',
    'Choose the swap date to see free bikes.':
        'Выберите дату замены, чтобы увидеть свободные байки.',
    'No other bike is free from this date to the return.':
        'С этой даты до возврата нет других свободных байков.',
    'Free bikes from the swap to the return':
        'Свободные байки с даты замены до возврата',
    'Swap bike': 'Сменить байк',
    'Bike swapped from the chosen date.': 'Байк заменён с выбранной даты.',
    'Rental with a bike swap': 'Аренда со сменой байка',
    'Copy picture (for Telegram)': 'Копировать картинку (для Telegram)',
    'Picture copied: paste it in Telegram with Ctrl+V':
        'Картинка скопирована: вставьте её в Telegram через Ctrl+V',
    'Could not copy the picture. Save it instead.':
        'Не удалось скопировать картинку. Сохраните её.',
    'Open the card large': 'Открыть карточку крупно',
    'Total for the whole rental': 'Итого за всю аренду',
    'Choose the swap date and time.': 'Укажите дату и время замены.',
    'A bike can be swapped from a date only in a confirmed or active booking.':
        'Сменить байк с даты можно только в подтверждённой или активной брони.',
    'The swap date must be after the pickup day and before the return day.':
        'Дата замены должна быть позже дня выдачи и раньше дня возврата.',
    'Mark the bike as handed over before recording a swap in the past.':
        'Чтобы записать замену в прошлом, сначала отметьте, что байк выдан.',
    'Add bike': 'Добавить байк',
    'Add a bike to this booking': 'Добавить байк в бронирование',
    'The same customer, dates and delivery. Each bike gets its own price; the customer confirms all bikes with one link.':
        'Тот же клиент, даты и доставка. У каждого байка своя цена; клиент подтверждает все байки одной ссылкой.',
    'Bike added to the booking.': 'Байк добавлен в бронирование.',
    'Bikes in this booking': 'Байков в бронировании',
    'Approve all bikes': 'Подтвердить все байки',
    'All bikes in the booking approved.':
        'Все байки бронирования подтверждены.',
    'This booking': 'Эта бронь',
    'Total for all bikes': 'Итого за все байки',
    'The bikes have different dates. Align them before sending one link to the customer.':
        'У байков разные даты. Выровняйте их, прежде чем отправлять клиенту одну ссылку.',
    'The link covers all bikes in this booking.':
        'Ссылка охватывает все байки этого бронирования.',
    'This bike is already in the booking.':
        'Этот байк уже есть в бронировании.',
    'A bike can be added only to an open pending request.':
        'Добавить байк можно только в открытую ожидающую заявку.',
    'Every bike in the booking must still be a pending request.':
        'Все байки бронирования должны быть в статусе ожидающей заявки.',
    'All bikes in the booking must have the same dates and times.':
        'У всех байков бронирования должны совпадать даты и время.',
    'A link can be sent only when every bike is an open pending request.':
        'Ссылку можно отправить, только когда все байки — открытые ожидающие заявки.',
    'The booking changed. Refresh before retrying.':
        'Бронирование изменилось. Обновите страницу и попробуйте снова.',
    'This booking has only one bike.': 'В этом бронировании только один байк.',
    'Choose a different vehicle.': 'Выберите другую технику.',
    'This vehicle is not in service.': 'Эта техника не в работе.',
    'The vehicle cannot be changed in the current booking status.':
        'В текущем статусе брони технику сменить нельзя.',
    'Set final price': 'Установить итоговую цену',
    'The automatic calculation remains in history.':
        'Автоматический расчёт останется в истории.',
    'Save price': 'Сохранить цену',
    'Recalculate price': 'Пересчитать цену',
    'A new automatic price version will be created from the current dates and tariffs. Any manual final price will remain in history but will no longer be current.':
        'По текущим датам и тарифам будет создана новая версия автоматической цены. Ручная цена останется в истории, но перестанет быть текущей.',
    'Keep current price': 'Оставить текущую цену',
    'This note is visible to administrators only.':
        'Эта заметка видна только администраторам.',
    Note: 'Заметка',
    'Save note': 'Сохранить заметку',
    'The vehicle will be released immediately. This action is recorded in audit history.':
        'Техника будет освобождена сразу. Действие сохранится в истории аудита.',
    'Mark as no-show': 'Отметить неявку',
    'The booking must be approved and its pickup time must have passed.':
        'Бронирование должно быть подтверждено, а время выдачи уже пройти.',
    'Reason (optional)': 'Причина (необязательно)',
    'Confirm no-show': 'Подтвердить неявку',
    'Email address': 'Адрес электронной почты',
    'Your email address is unverified.':
        'Ваш адрес электронной почты не подтверждён.',
    'Click here to re-send the verification email.':
        'Нажмите здесь, чтобы отправить письмо повторно.',
    'A new verification link has been sent to your email address.':
        'Новая ссылка для подтверждения отправлена на вашу почту.',
    'Current password': 'Текущий пароль',
    'New password': 'Новый пароль',
    'Confirm password': 'Подтвердите пароль',
    'This is a secure area of the application. Please confirm your password before continuing.':
        'Это защищённый раздел. Чтобы продолжить, введите пароль ещё раз.',
    'Confirm with passkey': 'Подтвердить ключом доступа',
    'Confirming...': 'Подтверждаем...',
    'Or confirm with password': 'Или введите пароль',
    Password: 'Пароль',
    'Telegram notifications': 'Уведомления Telegram',
    'Connect your personal Telegram account to receive administrator alerts':
        'Подключите личный аккаунт Telegram для получения уведомлений администратора',
    'Legacy recipient is active': 'Активен прежний получатель',
    'The previous server recipient still receives alerts. It will be replaced as soon as the first administrator connects Telegram here.':
        'Прежний получатель с сервера пока получает уведомления. Он будет заменён, как только первый администратор подключит здесь Telegram.',
    'Your Telegram account': 'Ваш аккаунт Telegram',
    'Telegram account': 'Аккаунт Telegram',
    Connected: 'Подключён',
    'Not connected': 'Не подключён',
    'Each administrator connects a separate Telegram account. Alerts are sent independently to every active recipient.':
        'Каждый администратор подключает отдельный аккаунт Telegram. Уведомления отправляются независимо каждому активному получателю.',
    'Active recipients: :count': 'Активных получателей: :count',
    'Connected account': 'Подключённый аккаунт',
    Connection: 'Подключение',
    'Last successful test': 'Последняя успешная проверка',
    'Not yet': 'Ещё не выполнялась',
    'Send test message': 'Отправить тестовое сообщение',
    'Sending…': 'Отправка…',
    'Replace Telegram account': 'Заменить аккаунт Telegram',
    'Disconnect Telegram': 'Отключить Telegram',
    'Disconnect Telegram?': 'Отключить Telegram?',
    'This administrator will stop receiving alerts. Other connected administrators will not be affected.':
        'Этот администратор перестанет получать уведомления. Подключения других администраторов не изменятся.',
    Disconnect: 'Отключить',
    'Finish connecting in Telegram': 'Завершите подключение в Telegram',
    'Open the bot and send this one-time command. Do not share it with anyone.':
        'Откройте бота и отправьте эту одноразовую команду. Никому её не передавайте.',
    'Your current account remains connected until the new command is accepted.':
        'Текущий аккаунт останется подключённым, пока новая команда не будет принята.',
    Copied: 'Скопировано',
    'Copy command': 'Скопировать команду',
    'Copy failed. Select the command and copy it manually.':
        'Не удалось скопировать. Выделите команду и скопируйте её вручную.',
    'Code expires in :time': 'Код истечёт через :time',
    'Open Telegram bot': 'Открыть Telegram-бота',
    'Bot username is not configured': 'Имя Telegram-бота не настроено',
    'You can still copy the command, but the direct bot link is unavailable.':
        'Команду по-прежнему можно скопировать, но прямая ссылка на бота недоступна.',
    'Generating…': 'Создание…',
    'Generate a new code': 'Создать новый код',
    'Connect Telegram': 'Подключить Telegram',
    'How multiple administrators work':
        'Как работают несколько администраторов',
    'Every administrator signs in to the web panel and connects their own Telegram account here. Disconnecting one account never disables notifications for the others.':
        'Каждый администратор входит в веб-панель и подключает здесь свой аккаунт Telegram. Отключение одного аккаунта не выключает уведомления у остальных.',
    'Telegram binding code created.': 'Код подключения Telegram создан.',
    'Telegram test message sent.': 'Тестовое сообщение отправлено в Telegram.',
    'Telegram account disconnected.': 'Аккаунт Telegram отключён.',
    'Connect a Telegram account before sending a test message.':
        'Подключите аккаунт Telegram перед отправкой тестового сообщения.',
    'The test message could not be delivered. Check the bot connection and try again.':
        'Не удалось доставить тестовое сообщение. Проверьте подключение бота и повторите попытку.',
    'Saved schemes': 'Сохранённые схемы',
    'Choose a scheme': 'Выберите схему',
    'No saved schemes': 'Сохранённых схем нет',
    'Scheme name': 'Название схемы',
    'Save scheme': 'Сохранить схему',
    'Overwrite scheme': 'Перезаписать схему',
    'Delete scheme': 'Удалить схему',
    'Delete this colour scheme?': 'Удалить эту цветовую схему?',
    'Table colours': 'Цвета таблицы',
    'Applies to both price tables. Saved in your account.':
        'Действует на обе таблицы цен. Сохраняется в вашем аккаунте.',
    'Highlight colour': 'Цвет подсветки',
    'Row highlight': 'Подсветка строки',
    'Column highlight': 'Подсветка столбца',
    'Cell highlight': 'Подсветка ячейки',
    'Season brightness': 'Яркость сезонов',
    Background: 'Фон',
    Text: 'Текст',
    'Secondary text': 'Второстепенный текст',
    'Grid lines': 'Линии сетки',
    'Season divider': 'Разделитель сезонов',
    'Season divider width': 'Толщина разделителя',
    'Reset colours': 'Сбросить цвета',
    'Move section up': 'Переместить блок выше',
    'Move section down': 'Переместить блок ниже',
    'Arrange panels': 'Расставить панели',
    Done: 'Готово',
    'Default order': 'Порядок по умолчанию',
    Finance: 'Финансы',
    'Private owner area': 'Личный раздел владельца',
    'Fleet finance': 'Финансы по технике',
    Overview: 'Обзор',
    'Year sheet': 'Лист года',
    'Previous year': 'Предыдущий год',
    'Next year': 'Следующий год',
    income: 'доход',
    expense: 'расход',
    retired: 'выведен из парка',
    'Net for the month': 'Чистыми за месяц',
    'Entries in this cell': 'Записей в этой клетке',
    'Days in this month: :count': 'Дней в этом месяце: :count',
    'booking total :total': 'вся бронь :total',
    'incl. delivery :amount': 'в т.ч. доставка :amount',
    'Delivery fees': 'Доставка (оплата)',
    'Delivery to customer': 'Доставка к клиенту',
    'Pickup from customer': 'Забор у клиента',
    'Delivery fees count as booking income in Finance and can be changed after the rental too.':
        'Доставка входит в доход брони в Финансах; её можно менять и после завершения аренды.',
    'Delivery fees saved.': 'Доставка сохранена.',
    'Change dates': 'Изменить даты',
    'Edit booking': 'Редактировать бронь',
    'No rentals in this month.': 'В этом месяце аренд нет.',
    'No expenses in this month.': 'В этом месяце расходов нет.',
    'Income comes from confirmed bookings, spread over the rental days, plus typed income. Expenses are the typed amounts and the purchase price in the month of purchase. To put an amount in a cell, select it and type the number, then press Enter. Tap a cell to see its amounts, add one with a date, category and note, change or remove it.':
        'Доход берётся из подтверждённых броней (делится по дням аренды) плюс вписанный доход. Расход: вписанные суммы и цена покупки в месяце покупки. Чтобы вписать сумму, выберите клетку, наберите число и нажмите Enter. Нажмите на клетку, чтобы увидеть её суммы, добавить новую с датой, категорией и заметкой, изменить или удалить.',
    'My balance': 'Мой баланс',
    'All groups': 'Все группы',
    'Finance group': 'Группа',
    'sold :date': 'продан :date',
    'Rental outside the system': 'Аренда вне системы',
    Sale: 'Продажа',
    'Deposit kept': 'Удержанный депозит',
    'Other income': 'Другой доход',
    'Oil change': 'Замена масла',
    Tyres: 'Шины',
    Repair: 'Ремонт',
    Instalment: 'Рассрочка',
    'Insurance and tax': 'Страховка и налог',
    Rent: 'Аренда помещения',
    Salary: 'Зарплата',
    Advertising: 'Реклама',
    'Other expense': 'Другой расход',
    'Finance settings': 'Настройки финансов',
    Groups: 'Группы',
    'Only groups counted in your balance appear under “My balance”. Partner bikes go to their own group.':
        'В «Моём балансе» видны только группы, которые считаются в ваш баланс. Байки партнёров держите в отдельной группе.',
    'Count in my balance': 'Считать в мой баланс',
    'My share, %': 'Моя доля, %',
    'Rows: :count': 'Строк: :count',
    'New group': 'Новая группа',
    'For example: partner bikes': 'Например: байки партнёра',
    'Add group': 'Добавить группу',
    'Sheet rows': 'Строки листа',
    'Every fleet vehicle has a row. Add rows for sold bikes, cars outside the bot and general costs (EXTRA).':
        'У каждого байка из парка уже есть строка. Добавьте строки для проданных байков, машин вне бота и общих расходов (EXTRA).',
    'No rows in this group yet.': 'В этой группе пока нет строк.',
    'Fleet vehicle: :name': 'Байк из парка: :name',
    'General row': 'Общая строка',
    'Bike outside the fleet': 'Байк вне парка',
    Group: 'Группа',
    'Appraised value': 'Оценка стоимости',
    'Sold on': 'Дата продажи',
    'Sold for': 'Продан за',
    'New row': 'Новая строка',
    'For example: EXTRA or GPX Legend SOLD':
        'Например: EXTRA или GPX Legend SOLD',
    Kind: 'Вид',
    'General row (EXTRA)': 'Общая строка (EXTRA)',
    'Add row': 'Добавить строку',
    'Remove the group ":name"?': 'Удалить группу «:name»?',
    'Remove the row ":name"?': 'Удалить строку «:name»?',
    'Every change here is written to the audit log with your name. Importing the Excel history comes in the next stage.':
        'Каждое изменение здесь записывается в журнал с вашим именем. Загрузить историю из Excel можно будет на следующем этапе.',
    'Move the rows of this group to another group first.':
        'Сначала перенесите строки этой группы в другую группу.',
    'At least one group must stay.': 'Должна остаться хотя бы одна группа.',
    'A fleet vehicle row cannot be removed here.':
        'Строку байка из парка здесь удалить нельзя.',
    'This row has amounts. Remove them first.':
        'В этой строке есть суммы. Сначала удалите их.',
    'This row has monthly payments. Remove them first.':
        'У этой строки есть ежемесячные платежи. Сначала удалите их.',
    'monthly payment': 'ежемесячный платёж',
    'the purchase price is changed on the Overview tab':
        'цена покупки меняется на вкладке «Обзор»',
    'Change the amount': 'Изменить сумму',
    'Add an amount': 'Добавить сумму',
    'Amount, THB': 'Сумма, THB',
    'Odometer, km': 'Пробег, км',
    km: 'км',
    Add: 'Добавить',
    'Remove this amount?': 'Удалить эту сумму?',
    'Groups, rows and monthly payments are set up on the Settings tab. Every change is written to the audit log with your name.':
        'Группы, строки и ежемесячные платежи настраиваются на вкладке «Настройки». Каждое изменение записывается в журнал с вашим именем.',
    'Monthly payments': 'Ежемесячные платежи',
    'Instalments and other amounts that repeat every month. On its day the payment is added to the row by itself. Earlier months are not filled in: type them or import them.':
        'Рассрочка и другие суммы, которые повторяются каждый месяц. В свой день платёж сам добавляется в строку. Прошлые месяцы не заполняются: впишите их или загрузите из Excel.',
    'No monthly payments yet.': 'Ежемесячных платежей пока нет.',
    Row: 'Строка',
    'Day of month': 'День месяца',
    'Until (optional)': 'До (необязательно)',
    'Add monthly payment': 'Добавить ежемесячный платёж',
    'Stop this monthly payment? Amounts already added stay.':
        'Остановить этот ежемесячный платёж? Уже внесённые суммы останутся.',
    Summary: 'Сводка',
    'Fleet payback': 'Окупаемость парка',
    'Expenses to income': 'Расходы к доходу',
    'Cash flow': 'Движение денег',
    Income: 'Доход',
    Expenses: 'Расходы',
    'Net result': 'Итог',
    'Expense structure': 'Структура расходов',
    'New vehicles': 'Новая техника',
    Service: 'Обслуживание',
    'No expenses in this period.': 'За этот период расходов нет.',
    'Only purchases and service entered here are counted. Loans, leasing and other costs are not included yet.':
        'Считаются только покупки и обслуживание, внесённые здесь. Кредиты, лизинг и прочие расходы пока не учитываются.',
    'Income by months': 'Доход по месяцам',
    Purchase: 'Покупка',
    Payback: 'Окупаемость',
    'paid off': 'окупился',
    'not set': 'не указана',
    'Purchase price, THB': 'Цена покупки, THB',
    'Purchase date': 'Дата покупки',
    'Service history': 'История обслуживания',
    'No service records yet.': 'Записей об обслуживании пока нет.',
    'What was done': 'Что сделано',
    'Cost, THB': 'Стоимость, THB',
    'Add record': 'Добавить запись',
    'Delete this service record?': 'Удалить эту запись об обслуживании?',
    'Income for all time': 'Доход за всё время',
    'Service for all time': 'Обслуживание за всё время',
    'Dashboard colours': 'Цвета дашборда',
    Look: 'Оформление',
    Default: 'Обычное',
    Blue: 'Синяя',
    Black: 'Чёрная',
    Silver: 'Серебристая',
    'to the previous month': 'к прошлому месяцу',
    'to the previous period': 'к прошлому периоду',
    'Still expected': 'Ещё ожидается',
    margin: 'рентабельность',
    'd. per booking': 'дн. на бронь',
    'Income dynamics': 'Динамика дохода',
    '3 months': '3 мес',
    '6 months': '6 мес',
    'Income by model': 'Доход по моделям',
    'share of income': 'доля дохода',
    'Total income': 'Весь доход',
    Others: 'Остальные',
    'No income in this period.': 'За этот период дохода нет.',
    'Fleet days': 'Дни парка',
    'vehicle-days': 'машино-дней',
    Rented: 'В аренде',
    'In service': 'На ремонте',
    Free: 'Свободно',
    'Fleet leaders': 'Лидеры и отстающие',
    'Top earners': 'Больше всех заработали',
    'Idle most': 'Чаще всего простаивали',
    'Data for the period': 'Данные за период',
    'vehicles in the report': 'единиц техники в отчёте',
    'Saved in your account.': 'Сохраняется в вашем аккаунте.',
    Cards: 'Карточки',
    Accent: 'Акцент',
    'Income colour': 'Цвет дохода',
    'Expense colour': 'Цвет расходов',
    'Warm colour': 'Тёплый цвет',
    'purchase · income · service': 'покупка · доход · обслуживание',
    seasons: 'сезоны',
    'Save purchase': 'Сохранить покупку',
    Date: 'Дата',
    'Net for period': 'Итог за период',
    Scooters: 'Скутеры',
    Show: 'Показать',
    'This month': 'Этот месяц',
    'This year': 'Этот год',
    'Last 12 months': 'Последние 12 месяцев',
    Revenue: 'Выручка',
    'of which not yet started': 'из них ещё не начались',
    Utilisation: 'Загрузка',
    'rental days': 'дней аренды',
    'Per vehicle': 'На единицу техники',
    'Idle vehicles': 'Простаивает техники',
    'Maintenance days': 'Дней на обслуживании',
    Incidents: 'Инциденты',
    'No vehicles of this type.': 'Техники этого типа нет.',
    'Confirmed, active and completed rentals. Revenue is spread evenly over rental days, so a rental crossing the period counts only its days inside it.':
        'Учитываются подтверждённые, активные и завершённые аренды. Выручка распределяется равномерно по дням аренды: если аренда выходит за границы периода, в расчёт попадают только дни внутри него.',
    // Vehicle maintenance block: plate, service log, insurance and taxes.
    Garage: 'Гараж',
    'Admin only. Service costs and insurance prices are added to Finance automatically.':
        'Видно только в админке. Стоимость обслуживания и страховок автоматически попадает в Финансы.',
    'Number plate': 'Номерной знак',
    'Number plate (Latin)': 'Номер латиницей',
    'e.g. 1KK 1234 Surat Thani': 'напр. 1KK 1234 Surat Thani',
    'Original plate (Thai)': 'Оригинальный номер (по-тайски)',
    'Exactly as on the plate, with the province':
        'Точно как на табличке, с провинцией',
    'Save plate': 'Сохранить номер',
    'All records (:count)': 'Все записи (:count)',
    'No documents yet': 'Документов пока нет',
    'Open a vehicle to add a service record or an odometer reading.':
        'Откройте байк, чтобы добавить запись об обслуживании или пробег.',
    'Name, plate or chassis number': 'Название, номер или номер шасси',
    'No vehicles found.': 'Байки не найдены.',
    'Chassis number': 'Номер шасси',
    'Engine number': 'Номер двигателя',
    'From the green book': 'Из зелёной книжки',
    Chassis: 'Шасси',
    'Admin only. Insurance and tax prices are added to Finance automatically.':
        'Видно только в админке. Стоимость страховок и налогов автоматически попадает в Финансы.',
    'Admin only. Service costs are added to Finance automatically.':
        'Видно только в админке. Стоимость обслуживания автоматически попадает в Финансы.',
    'Service log': 'Журнал обслуживания',
    'Save record': 'Сохранить запись',
    'Insurance and taxes': 'Страховка и налоги',
    'Valid from': 'Действует с',
    '+1 year': '+1 год',
    Company: 'Компания',
    'Policy / receipt number': 'Номер полиса / квитанции',
    'No insurance or tax records yet.':
        'Записей о страховке и налогах пока нет.',
    'Delete this record? Its amount is removed from Finance too.':
        'Удалить запись? Её сумма будет удалена и из Финансов.',
    Tires: 'Шины',
    Insurance: 'Страховка',
    'Compulsory insurance': 'Обязательная страховка (พ.ร.บ.)',
    'Road tax': 'Дорожный налог',
    Compulsory: 'พ.ร.บ.',
    Tax: 'Налог',
    'Ends today': 'Истекает сегодня',
    ':count days left': 'Осталось дней: :count',
    Valid: 'Действует',
    ':count records': 'записей: :count',
    'No service yet': 'Обслуживания ещё не было',
    Oil: 'Масло',
    'Front tire': 'Передняя шина',
    'Rear tire': 'Задняя шина',
    Brakes: 'Тормоза',
    Battery: 'Аккумулятор',
    Choose: 'Выберите',
    'Details (optional)': 'Подробности (необязательно)',
    Mileage: 'Пробег',
    'Readings from the odometer with their dates. Kilometres typed in the service log count too.':
        'Показания одометра с датами. Километры из журнала обслуживания тоже учитываются.',
    'Note (optional)': 'Заметка (необязательно)',
    'e.g. returned by customer': 'напр. вернул клиент',
    'Delete this mileage reading?': 'Удалить это показание пробега?',
    'Show less': 'Свернуть',
    'Show all (:count)': 'Показать все (:count)',
    'e.g. Motul 10W-40, new tire IRC, brake pads':
        'напр. Motul 10W-40, новая шина IRC, тормозные колодки',
};

function isLocale(value: string | null): value is AppLocale {
    return value === 'en' || value === 'ru';
}

function browserLocale(): AppLocale {
    if (typeof navigator === 'undefined') {
        return 'en';
    }

    return navigator.language.toLowerCase().startsWith('ru') ? 'ru' : 'en';
}

function storedLocale(): AppLocale {
    if (typeof window === 'undefined') {
        return 'en';
    }

    const stored = localStorage.getItem(STORAGE_KEY);

    return isLocale(stored) ? stored : browserLocale();
}

const locale = ref<AppLocale>('en');

function applyDocumentLocale(value: AppLocale): void {
    if (typeof document === 'undefined') {
        return;
    }

    document.documentElement.lang = value;
}

export function initializeLocale(): void {
    locale.value = storedLocale();
    applyDocumentLocale(locale.value);
}

export function getActiveLocale(): AppLocale {
    return locale.value;
}

export function useLocale() {
    function updateLocale(value: AppLocale): void {
        locale.value = value;
        localStorage.setItem(STORAGE_KEY, value);
        document.cookie = `${COOKIE_KEY}=${value};path=/;max-age=31536000;SameSite=Lax`;
        applyDocumentLocale(value);
    }

    function t(
        message: string,
        replacements: Record<string, string | number> = {},
    ): string {
        const minimumDuration =
            /^Minimum rental duration is (\d+) days\.$/.exec(message);

        if (locale.value === 'ru' && minimumDuration) {
            return `Минимальный срок аренды: ${minimumDuration[1]} дн.`;
        }

        const translated =
            locale.value === 'ru'
                ? (russianMessages[message] ?? message)
                : message === 'Days count'
                  ? ':count rental days'
                  : message;

        return Object.entries(replacements).reduce(
            (result, [key, value]) =>
                result.replaceAll(`:${key}`, String(value)),
            translated,
        );
    }

    return {
        locale,
        t,
        updateLocale,
    };
}
