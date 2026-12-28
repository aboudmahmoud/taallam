<?php

declare(strict_types=1);

namespace App\Demo;

/** Common Egyptian names, dealt out in a fixed order so that every run makes the same people. */
final class DemoNames
{
    private const array BOYS = [
        ['محمد', 'Mohamed'], ['أحمد', 'Ahmed'], ['محمود', 'Mahmoud'], ['علي', 'Ali'], ['حسن', 'Hassan'], ['حسين', 'Hussein'], ['إبراهيم', 'Ibrahim'],
        ['عبد الله', 'Abdallah'], ['خالد', 'Khaled'], ['زياد', 'Ziad'], ['مازن', 'Mazen'], ['ياسين', 'Yassin'], ['سيف', 'Seif'], ['مروان', 'Marwan'],
        ['كريم', 'Karim'], ['بلال', 'Belal'], ['طه', 'Taha'], ['إياد', 'Eyad'], ['مينا', 'Mina'], ['بيتر', 'Peter'], ['حمزة', 'Hamza'], ['أنس', 'Anas'], ['فارس', 'Fares'],
    ];

    private const array GIRLS = [
        ['سارة', 'Sara'], ['نور', 'Nour'], ['ملك', 'Malak'], ['جنى', 'Jana'], ['سلمى', 'Salma'], ['هنا', 'Hana'], ['رقية', 'Roqaya'], ['آية', 'Aya'],
        ['حبيبة', 'Habiba'], ['شهد', 'Shahd'], ['روان', 'Rawan'], ['ندى', 'Nada'], ['مي', 'Mai'], ['دينا', 'Dina'], ['ياسمين', 'Yasmin'], ['بسنت', 'Bassant'],
        ['مارينا', 'Marina'], ['ليان', 'Layan'], ['تالا', 'Tala'], ['رنا', 'Rana'], ['فاطمة', 'Fatma'],
    ];

    private const array FATHERS = [
        ['سامي', 'Samy'], ['عادل', 'Adel'], ['مصطفى', 'Mostafa'], ['شريف', 'Sherif'], ['وائل', 'Wael'], ['هشام', 'Hisham'], ['أشرف', 'Ashraf'], ['ياسر', 'Yasser'],
        ['عماد', 'Emad'], ['مجدي', 'Magdy'], ['رامي', 'Ramy'], ['تامر', 'Tamer'], ['حسام', 'Hossam'], ['أيمن', 'Ayman'], ['نبيل', 'Nabil'], ['جمال', 'Gamal'], ['وليد', 'Walid'],
    ];

    private const array FAMILIES = [
        ['السيد', 'El Sayed'], ['عبد الرحمن', 'Abdelrahman'], ['الشافعي', 'El Shafei'], ['منصور', 'Mansour'], ['سليمان', 'Soliman'], ['حجازي', 'Hegazy'],
        ['البدري', 'El Badry'], ['عثمان', 'Osman'], ['فوزي', 'Fawzy'], ['الجندي', 'El Gendy'], ['زكي', 'Zaki'], ['شاكر', 'Shaker'], ['رزق', 'Rizk'],
        ['المصري', 'El Masry'], ['بدوي', 'Badawy'], ['صبري', 'Sabry'], ['غنيم', 'Ghoneim'], ['الطيب', 'El Tayeb'], ['حلمي', 'Helmy'],
    ];

    private int $n = 0;

    /**
     * @param  array{0: array{0: string, 1: string}, 1: array{0: string, 1: string}}|null  $parent  the parent's own names, for a brother or a sister
     * @return array{name: array{ar: string, en: string}, female: bool, parent: array{0: array{0: string, 1: string}, 1: array{0: string, 1: string}}, parentName: array{ar: string, en: string}}
     */
    public function child(?array $parent = null): array
    {
        $n = $this->n++;
        $female = $n % 2 === 1;
        $own = $female ? self::GIRLS[intdiv($n, 2) % count(self::GIRLS)] : self::BOYS[intdiv($n, 2) % count(self::BOYS)];
        $parent ??= [self::FATHERS[($n * 7 + intdiv($n, 17)) % count(self::FATHERS)], self::FAMILIES[($n * 5 + intdiv($n, 19)) % count(self::FAMILIES)]];
        [$father, $family] = $parent;

        return [
            'name' => ['ar' => "{$own[0]} {$father[0]} {$family[0]}", 'en' => "{$own[1]} {$father[1]} {$family[1]}"], 'female' => $female,
            'parent' => $parent, 'parentName' => ['ar' => "{$father[0]} {$family[0]}", 'en' => "{$father[1]} {$family[1]}"],
        ];
    }
}
