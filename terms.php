<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/legal.php';

// Template text: have it checked against your own situation before relying on it.
$pPreview = money(plan_price('preview'));
$pFull = money(plan_price('full'));
$pUpgrade = money(plan_price('upgrade'));
$mail = '<a href="mailto:' . h(business_email()) . '">' . h(business_email()) . '</a>';
$retries = (int)(cfg('free_retries') ?? 1);
$cr1 = h(credits_money(1));
[$tMin, $tMax] = topup_limits();
$tMin = h(money($tMin));
$tMax = h(money($tMax));

$sections = [
    'en' => [
        ['1. The service', [
            'The free scan is an automated assessment of the public web page at the address you submit (a homepage or any other page): a design score against a fixed rubric, and the full technical results for speed, search basics, accessibility and security.',
            "There are two paid options. <b>Redesign</b> (" . h($pPreview) . ", one payment): one automatically generated concept for the redesigned page, shown online as a view-only page on desktop and phone with a preview mark across it, without a download, plus the written design review with the three most important design priorities. <b>Complete package</b> (" . h($pFull) . ", one payment): everything in the Redesign, plus all five design priorities and the concept as the real page without the preview mark, online and as a downloadable HTML file, and {$retries} free new version(s) of the concept made with your own instructions. If you bought the Redesign, you can upgrade to the Complete package for the difference (" . h($pUpgrade) . "). Delivery is usually within ten minutes.",
            "<b>Credits</b> are prepaid for signed-in accounts, in any amount from {$tMin} to {$tMax}; one credit is worth {$cr1}. Credits buy the Complete package for a page you scan, or for pages of a whole site you choose on the site page. The price of each page in credits depends on its size (longer pages, and pages made to match another page's look, cost more) and is always shown before you spend anything. Credits do not expire and cannot be exchanged for cash. If a redesign paid for with credits cannot be generated at all, its credits are returned to your account automatically.",
        ]],
        ['2. What the results are', [
            'Scores and findings are produced automatically, partly by an AI model and partly by Google PageSpeed Insights. They are an informed assessment, not a guarantee, and can vary slightly between scans.',
            'The redesign is a design concept built from the content of the page you scanned. It is not a finished website. Stock photographs in it are placeholders for your own and are credited to their photographers on the page.',
        ]],
        ['3. Price and payment', [
            'Prices are shown before you pay and include any VAT that applies. Payment is handled by Stripe; we never see or store your card details.',
        ]],
        ['4. Right of withdrawal', [
            'Consumers in the EU normally have 14 days to withdraw from a contract made online. Because the report and the concept are supplied immediately at your express request, and you acknowledge before paying that the right of withdrawal then ends, it ends once they have been provided.',
            "Credits you have not used can be refunded within 14 days of the top-up: email {$mail}. Credits that have been spent count as Complete packages supplied at your request.",
        ]],
        ['5. Our refund promise', [
            "Separately from the legal right above: if the redesign cannot be generated for your site, or you are not satisfied with the result, email {$mail} within 14 days of your purchase and we will either fix it or refund the full price.",
        ]],
        ['6. Your responsibilities', [
            'Only submit websites you own or have permission to assess. We read only the public page you enter (for a whole-site order, the public pages linked from it and listed in its sitemap) and never log in to anything.',
        ]],
        ['7. Using the results', [
            'You may use the report and the concept freely for your own business or for a client whose site it is, including the downloaded files. If you would like the concept built on your real website, we can quote for that as a separate job.',
            'We show a before and after as a public example only if you agree to it, at checkout or on your report. You can withdraw that consent on your report at any time, and we then take the example down.',
        ]],
        ['8. Liability', [
            'We take care to make the service accurate and available, but it is provided as described above. Our total liability for a purchase is limited to the price you paid, except where the law does not allow this limit.',
        ]],
        ['9. Complaints and law', [
            "Send any complaint to {$mail} and we will reply within 14 days. Consumers can also contact the Bulgarian Commission for Consumer Protection (kzp.bg). These terms are governed by Bulgarian law, without affecting the protection your own country's consumer law gives you.",
        ]],
    ],
    'bg' => [
        ['1. Услугата', [
            'Безплатната проверка е автоматична оценка на публичната уеб страница на адреса, който въвеждате (началната или която и да е друга страница): оценка на дизайна по фиксирана скала и пълните технически резултати за скорост, основи за търсачки, достъпност и сигурност.',
            "Има две платени възможности. <b>Нов дизайн</b> (" . h($pPreview) . ", еднократно): една автоматично генерирана концепция за нов дизайн на страницата, показана онлайн само за разглеждане на компютър и телефон, със знак „Преглед“ върху нея и без изтегляне, плюс писмения анализ на дизайна с трите най-важни приоритета. <b>Пълен пакет</b> (" . h($pFull) . ", еднократно): всичко от „Нов дизайн“, плюс всичките пет приоритета по дизайна и концепцията като истинска страница без знака, онлайн и като HTML файл за изтегляне, както и {$retries} безплатна(и) нова(и) версия(и) на концепцията по ваши указания. Ако сте купили „Нов дизайн“, можете да надградите до „Пълен пакет“ срещу разликата (" . h($pUpgrade) . "). Обикновено доставката е до десет минути.",
            "<b>Кредитите</b> се зареждат предварително от потребители с профил, в сума по избор от {$tMin} до {$tMax}; един кредит струва {$cr1}. С тях се купува пълният пакет за проверена страница или за избрани страници от цял сайт на страницата за сайтове. Цената на всяка страница в кредити зависи от размера ѝ (по-дългите страници и страниците, които следват визията на друга страница, струват повече) и винаги се показва, преди да похарчите нещо. Кредитите не изтичат и не могат да бъдат заменени за пари. Ако нов дизайн, платен с кредити, изобщо не може да бъде генериран, кредитите се връщат автоматично в профила ви.",
        ]],
        ['2. Какво представляват резултатите', [
            'Оценките и забележките се изготвят автоматично, отчасти от AI модел и отчасти от Google PageSpeed Insights. Те са обоснована оценка, а не гаранция, и може леко да се различават между проверките.',
            'Новият дизайн е концепция, изградена от съдържанието на проверената страница. Той не е готов уебсайт. Стоковите снимки в него са временни, вместо вашите собствени, и авторите им са посочени на страницата.',
        ]],
        ['3. Цена и плащане', [
            'Цените се показват преди плащане и включват ДДС, когато е приложим. Плащането се обработва от Stripe; ние никога не виждаме и не съхраняваме данните на картата ви.',
        ]],
        ['4. Право на отказ', [
            'Потребителите в ЕС обикновено имат 14 дни да се откажат от договор, сключен онлайн. Тъй като докладът и концепцията се предоставят незабавно по ваше изрично искане и преди плащане потвърждавате, че правото на отказ отпада, то отпада след предоставянето им.',
            "Неизползваните кредити могат да бъдат възстановени до 14 дни от зареждането: пишете на {$mail}. Похарчените кредити се считат за пълни пакети, предоставени по ваше искане.",
        ]],
        ['5. Нашето обещание за връщане на парите', [
            "Отделно от законовото право по-горе: ако новият дизайн не може да бъде генериран за сайта ви или не сте доволни от резултата, пишете на {$mail} до 14 дни от покупката и ние ще го поправим или ще върнем цялата сума.",
        ]],
        ['6. Вашите задължения', [
            'Въвеждайте само сайтове, които са ваши или за които имате разрешение. Четем само публичната страница, която въведете (при поръчка за цял сайт — публичните страници, към които тя води и които са в картата на сайта), и никога не влизаме в профили.',
        ]],
        ['7. Използване на резултатите', [
            'Можете свободно да използвате доклада и концепцията за своя бизнес или за клиент, чийто е сайтът, включително изтеглените файлове. Ако искате концепцията да бъде изградена на истинския ви сайт, можем да ви дадем оферта за това като отделна поръчка.',
            'Показваме „преди“ и „след“ като публичен пример само ако сте съгласни с това при плащането или в доклада си. Можете да оттеглите съгласието си в доклада по всяко време и тогава сваляме примера.',
        ]],
        ['8. Отговорност', [
            'Полагаме грижа услугата да е точна и достъпна, но тя се предоставя както е описано по-горе. Общата ни отговорност за една покупка е ограничена до платената цена, освен когато законът не допуска такова ограничение.',
        ]],
        ['9. Жалби и приложимо право', [
            "Изпращайте жалби на {$mail} и ще отговорим до 14 дни. Потребителите могат да се обърнат и към Комисията за защита на потребителите (kzp.bg). Тези условия се уреждат от българското право, без да се засяга защитата, която ви дава потребителското право на вашата държава.",
        ]],
    ],
];
legal_page('legal.terms.title', $sections[lang()] ?? $sections['en'], '13.11.2026');
