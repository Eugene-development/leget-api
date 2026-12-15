<?php

/**
 * Карта «шаблон → тип компонента → количество версий (v1…vN)».
 *
 * Ground truth — структура папок leget-main (v1…v4). Поддерживается вручную
 * при добавлении новых вариантов: бэкенд и фронт живут в разных контейнерах,
 * поэтому число вариантов декларируется здесь, а не обнаруживается сканом.
 *
 * Ключ первого уровня — templateId из config/templates.php. Пара «шаблон + тип»
 * обязательна: имена типов пересекаются между шаблонами (`ActionsCTA` есть
 * и в Promo-1, и в Promo-2; `Brands` — в Promo-1 и Promo-3), а папки v1…vN
 * существуют только у отдельных компонентов. Голое имя типа выдавало соседям вторую версию
 * без кода: артикулы `2.x.y.2` / `3.x.y.2` под несуществующие файлы, лишняя
 * карточка в каталоге `/_ds` и вариант в переключателе, молча рендерящийся как v1.
 *
 * Шаблон или тип не из списка считается односхемным (v1).
 * Для одного блока страницы задайте «/slug:Type»: этот ключ приоритетнее Type.
 */
return [
    // Promo-1 — версии типов на всех страницах шаблона.
    1 => [
        'HeroMain' => 4,
        'HomeFAQ' => 2,
        'ActionsCTA' => 4,
        'Brands' => 2,
        'ContactAddress' => 2,
        'ContactCTA' => 3,
        'ContactsHero' => 2,
        'ConsultationHero' => 2,
        'DesignProjectHero' => 2,
        'MeasurementHero' => 2,
        'FurnitureProjectHero' => 2,
        'AssemblyHero' => 2,
        'Direction' => 2,
        'Equipment' => 2,
        'Incentives' => 5,
        'MebelBenefits' => 2,
        'MebelProcess' => 3,
        'Mission' => 2,
        'Message' => 2,
        'ProjectsFeed' => 2,
        'PromoOffer' => 2,
        'Stage' => 2,
        '/stoleshnica:StoleshnicaBrands' => 2,
        'StoleshnicaBenefits' => 3,
        'StoleshnicaMaterials' => 2,
        '/stoleshnica:StoleshnicaServices' => 2,
        'Text' => 3,
        'UniversityJournal' => 2,
        'UniversityProgram' => 2,
        'UniversityApproach' => 2,
        'UniversityHero' => 2,
    ],

    // Ключ «страница:тип» переопределяет число только на данной странице.
    // Hero встречается и на других страницах Promo-2, где остаётся v1.
    2 => [
        '/:Hero' => 2,
        '/:Styles' => 2,
        '/:Advantages' => 2,
        '/actions:Hero' => 4,
        '/facades:FacadesCatalog' => 4,
        '/equipment:EquipmentHero' => 3,
        '/equipment:EquipmentAppliances' => 3,
        '/equipment:EquipmentWorktops' => 3,
        '/equipment:EquipmentPlumbing' => 3,
        '/equipment:EquipmentLighting' => 3,
        '/equipment:EquipmentStorage' => 3,
        '/equipment:EquipmentCTA' => 3,
    ],
    3 => [],
];
