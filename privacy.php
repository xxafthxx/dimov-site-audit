<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/legal.php';

// Template text: have it checked against your own situation before relying on it.
$mail = '<a href="mailto:' . h(business_email()) . '">' . h(business_email()) . '</a>';
$days = max(7, (int)(cfg('retention_days') ?: 60));

$sections = [
    'en' => [
        ['Who is responsible', [
            'The business named above is the controller of the personal data described here. For any privacy question or request, write to ' . $mail . '.',
        ]],
        ['What we collect and why', [
            '<b>The website address you submit</b> and the public content of that page, to produce the scan and the report.',
            '<b>Your IP address</b>, to limit how many scans one connection can run and to prevent abuse. It is deleted after 30 days.',
            '<b>Your email address and name</b>, received from Stripe when you pay, to send you the report link and to answer you.',
            '<b>Your account</b>, only if you create one: your email address, a one-way scrambled (hashed) form of your password that cannot be turned back into it, and which reports you saved. You can delete the account from your account page.',
            '<b>A sign-in cookie</b>, only after you sign in, to keep you signed in for up to 30 days. <b>A language cookie</b>, only when you choose a language. We use no analytics or advertising cookies. We count how many times the public pages are opened and from which site or link a visit came, per day, without cookies and without storing anything about you.',
            'We never receive or store your card details.',
        ]],
        ['Legal basis', [
            'Performing the contract you ask for (the scan and the paid report), our legitimate interest in preventing abuse of the free scan, and legal obligations such as keeping accounting records.',
        ]],
        ['Who else processes the data', [
            'Our web hosting provider, where the site and database run. Stripe, for payments. Google, which runs the speed test (PageSpeed Insights). The fonts are served from this site, so your browser does not contact Google for them; a redesigned page, when you open it, loads its own fonts from Google Fonts, as a real website would. Anthropic, whose AI model receives screenshots and the public content of the scanned page to write the review and the redesign. Unsplash, which receives the search terms used to find stock photos.',
            'Some of these companies are outside the EU, mainly in the United States. Transfers rely on safeguards recognised under EU law, such as the EU–US Data Privacy Framework or standard contractual clauses.',
        ]],
        ['How long we keep it', [
            "Scans that were not paid for are deleted after {$days} days. IP addresses are deleted after 30 days. Paid reports are kept so that your link keeps working, until you ask us to delete them. Payment records are kept by Stripe and by us for as long as accounting law requires.",
        ]],
        ['Your rights', [
            'You can ask for access to your data, for it to be corrected or deleted, to restrict or object to its use, and for a copy in a portable format. Write to ' . $mail . '.',
            'You can also complain to the Bulgarian Commission for Personal Data Protection (cpdp.bg) or the data protection authority in your country.',
        ]],
    ],
    'bg' => [
        ['Кой отговаря за данните', [
            'Посоченият по-горе бизнес е администратор на личните данни, описани тук. За въпроси и искания относно поверителността пишете на ' . $mail . '.',
        ]],
        ['Какво събираме и защо', [
            '<b>Уеб адреса, който въвеждате</b>, и публичното съдържание на тази страница, за да изготвим проверката и доклада.',
            '<b>IP адреса ви</b>, за да ограничим броя проверки от една връзка и да предотвратим злоупотреби. Изтрива се след 30 дни.',
            '<b>Имейла и името ви</b>, получени от Stripe при плащане, за да ви изпратим линка към доклада и да ви отговорим.',
            '<b>Профила ви</b>, само ако създадете такъв: имейл адреса ви, необратимо шифрован (хеширан) вид на паролата ви, от който тя не може да бъде възстановена, и кои доклади сте запазили. Можете да изтриете профила от страницата на профила си.',
            '<b>Бисквитка за вход</b>, само след като влезете, за да останете влезли до 30 дни. <b>Бисквитка за език</b>, само когато изберете език. Не използваме бисквитки за анализи или реклама. Броим колко пъти се отварят публичните страници и от кой сайт или линк идва посещението, по дни, без бисквитки и без да пазим нищо за вас.',
            'Никога не получаваме и не съхраняваме данните на картата ви.',
        ]],
        ['Правно основание', [
            'Изпълнение на договора, който заявявате (проверката и платения доклад), законният ни интерес да предотвратим злоупотреби с безплатната проверка и законови задължения, като водене на счетоводни записи.',
        ]],
        ['Кой друг обработва данните', [
            'Хостинг доставчикът ни, където работят сайтът и базата данни. Stripe, за плащанията. Google, който извършва теста за скорост (PageSpeed Insights). Шрифтовете се зареждат от този сайт, така че браузърът ви не се свързва с Google за тях; страница с нов дизайн, когато я отворите, зарежда шрифтовете си от Google Fonts, както би направил истински сайт. Anthropic, чийто AI модел получава екранни снимки и публичното съдържание на проверяваната страница, за да напише анализа и новия дизайн. Unsplash, който получава думите за търсене на стокови снимки.',
            'Някои от тези компании са извън ЕС, главно в САЩ. Предаването на данни се основава на предпазни мерки, признати от правото на ЕС, като Рамката за защита на данните между ЕС и САЩ или стандартни договорни клаузи.',
        ]],
        ['Колко дълго пазим данните', [
            "Неплатените проверки се изтриват след {$days} дни. IP адресите се изтриват след 30 дни. Платените доклади се пазят, за да продължи да работи линкът ви, докато не поискате да ги изтрием. Данните за плащанията се пазят от Stripe и от нас толкова дълго, колкото изисква счетоводното законодателство.",
        ]],
        ['Вашите права', [
            'Можете да поискате достъп до данните си, тяхното коригиране или изтриване, ограничаване или възражение срещу обработването им, както и копие в преносим формат. Пишете на ' . $mail . '.',
            'Можете също да подадете жалба до Комисията за защита на личните данни (cpdp.bg) или до органа по защита на данните във вашата държава.',
        ]],
    ],
];
legal_page('legal.privacy.title', $sections[lang()] ?? $sections['en'], '13.11.2026');
