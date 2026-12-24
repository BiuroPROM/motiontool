<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\models\db\VotingBlock;
use app\models\majorityType\IMajorityType;

/**
 * Every kind of voting PROM's Statut and regulations know, with its rules. Elections are deliberately
 * missing: they are secret, and nothing cast in this application is.
 */
class VoteTypes
{
    public const MAJORITY_IZBY_SIMPLE = 101;
    public const MAJORITY_IZBY_TWO_THIRDS = 102;
    public const MAJORITY_SECRET_REQUEST = 103;

    public const QUORUM_IZBY_HALF = 101;
    public const QUORUM_IZBY_THIRD = 102;

    public const PRESENCE = 'obecnosc';
    public const CIRCULATION = 'obiegowe';
    public const CIRCULATION_AMENDMENT = 'obiegowe_poprawki';

    private const G_RES = 'Uchwały: zwykła większość w każdej Izbie';
    private const G_23 = 'Uchwały: 2/3 w każdej Izbie';
    private const G_PROC = 'Sprawy proceduralne: cały Zjazd razem';
    private const G_FORMAL = 'Wnioski formalne: cały Zjazd razem';
    private const G_RADA = 'Rada Reprezentantów: wszyscy razem';

    /**
     * @return array<string, array{group: string, name: string, basis: string, rule: string, question?: string, amendment?: bool, mixed?: bool, strict?: bool, hint?: string}>
     * rule: izby | izby23 | razem | tajne; strict: the lower quorum of a second date does not apply
     */
    public static function zjazd(): array
    {
        $res = fn (string $name, string $basis, array $more = []): array => ['group' => self::G_RES, 'name' => $name, 'basis' => $basis, 'rule' => 'izby'] + $more;
        $two = fn (string $name, string $basis, array $more = []): array => ['group' => self::G_23, 'name' => $name, 'basis' => $basis, 'rule' => 'izby23'] + $more;
        $proc = fn (string $name, string $basis, array $more = []): array => ['group' => self::G_PROC, 'name' => $name, 'basis' => $basis, 'rule' => 'razem'] + $more;
        $formal = fn (string $name, string $question, array $more = []): array => ['group' => self::G_FORMAL, 'name' => $name, 'basis' => '§ 6 Regulaminu Zjazdu, § 19 ust. 6 Statutu', 'rule' => 'razem', 'question' => $question] + $more;

        return [
            'uchwala' => $res('Uchwała', '§ 19 ust. 1–3, § 29 ust. 1–2 Statutu'),
            'poprawka' => $res('Poprawka do projektu uchwały', '§ 19 ust. 1–3 Statutu, regulamin obrad', ['amendment' => true, 'hint' => 'Statut nie określa trybu dla poprawek. Przyjęto zasady jak dla uchwały.']),
            'czlonek_przyjecie' => $res('Przyjęcie członka zwyczajnego', '§ 25 ust. 1 Statutu'),
            'czlonek_kategoria' => $res('Zmiana kategorii członkostwa', 'przepisy Statutu o kategoriach członkostwa, § 19 Statutu'),
            'sprawozdanie' => $res('Przyjęcie sprawozdania', '§ 25 ust. 1 Statutu'),
            'absolutorium' => $res('Udzielenie absolutorium', '§ 25 ust. 1 Statutu', ['hint' => 'Na wniosek Komisji Rewizyjnej, osobno dla każdej osoby.']),
            'skladki' => $res('Wysokość składek członkowskich', '§ 25 ust. 1 Statutu'),
            'przystapienie' => $res('Przystąpienie do organizacji lub wystąpienie z niej', '§ 25 ust. 1 Statutu'),
            'regulamin' => $res('Regulamin wewnętrzny albo Strategia PROM', '§ 25 ust. 1 Statutu'),

            'statut' => $two('Zmiana Statutu', '§ 29 ust. 4 Statutu', ['strict' => true, 'hint' => 'Kworum stwierdza Komisja Skrutacyjno-Wyborcza. Projekt trzeba było wysłać co najmniej 30 dni przed Zjazdem.']),
            'rozwiazanie' => $two('Rozwiązanie Rady', '§ 54 ust. 2 Statutu', ['strict' => true, 'hint' => 'Wymaga przyjęcia na dwóch kolejnych Zjazdach w odstępie co najmniej 3 miesięcy. Kworum stwierdza Komisja Skrutacyjno-Wyborcza.']),
            'wykluczenie' => $two('Wykluczenie członka zwyczajnego', 'przepisy Statutu o wykluczeniu członka, § 19 Statutu'),
            'odwolanie' => $two('Odwołanie od wykluczenia przez Zarząd', 'przepisy Statutu o wykluczeniu członka, § 19 Statutu'),
            'kadencja' => $two('Przedłużenie kadencji władz', '§ 46 ust. 1 Statutu', ['hint' => 'Jednorazowo, najwyżej o 6 miesięcy.']),

            'porzadek' => $proc('Przyjęcie albo zmiana porządku obrad', '§ 19 ust. 6 Statutu'),
            'projekt_z_sali' => $proc('Włączenie projektu uchwały do porządku obrad', '§ 28 ust. 4, § 19 ust. 6 Statutu'),
            'regulamin_obrad' => $proc('Przyjęcie regulaminu obrad', '§ 19 ust. 6, § 28 ust. 6 Statutu'),
            'prezydium' => $proc('Wybór Prezydium Zjazdu', '§ 19 ust. 6 Statutu, § 3 Regulaminu Zjazdu'),
            'komisja' => $proc('Wybór Komisji Skrutacyjno-Wyborczej lub innej komisji', '§ 19 ust. 6 Statutu, § 4 Regulaminu Zjazdu'),
            'proceduralne' => $proc('Inna sprawa proceduralna', '§ 19 ust. 6 Statutu'),

            'przerwa' => $formal('Wniosek o przerwę', 'Czy zarządzić przerwę w obradach?', ['hint' => 'Po przegłosowaniu kliknij „Ogłoś przerwę”.']),
            'dyskusja_otwarcie' => $formal('Wniosek o otwarcie dyskusji', 'Czy otworzyć dyskusję?'),
            'dyskusja_zamkniecie' => $formal('Wniosek o zamknięcie dyskusji', 'Czy zamknąć dyskusję?'),
            'czas' => $formal('Wniosek o ograniczenie czasu wypowiedzi lub dyskusji', 'Czy ograniczyć czas wypowiedzi?'),
            'lista_kandydatow' => $formal('Wniosek o zamknięcie listy kandydatów', 'Czy zamknąć listę kandydatów?'),
            'prezydium_zmiana' => $formal('Wniosek o zmianę w składzie Prezydium lub komisji', 'Czy zmienić skład?'),
            'porzadkowy' => $formal('Inny wniosek porządkowy', 'Czy przyjąć wniosek?'),
            'glosowanie_tajne' => ['rule' => 'tajne', 'basis' => '§ 23 ust. 6 Statutu', 'hint' => 'Wystarczy poparcie 10% obecnych z prawem głosu, nie mniej niż 3 osoby. Samo głosowanie tajne przeprowadź na kartach.'] + $formal('Wniosek o głosowanie tajne', 'Czy popierasz wniosek o głosowanie tajne?'),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function rada(): array
    {
        $make = fn (string $name, string $basis, array $more = []): array => ['group' => self::G_RADA, 'name' => $name, 'basis' => $basis, 'rule' => 'razem'] + $more;
        return [
            'ogolne' => $make('Głosowanie ogólne nad dokumentami', '§ 42 ust. 5 Statutu, § 5 Regulaminu Rady Reprezentantów', ['mixed' => true, 'hint' => 'Możesz zaznaczyć kilka projektów i poprawek naraz.']),
            'stanowisko' => $make('Stanowisko na posiedzeniu', '§ 42 ust. 5 Statutu, § 5 Regulaminu Rady Reprezentantów'),
            'poprawka' => $make('Poprawka do projektu stanowiska', '§ 42 ust. 5 Statutu', ['amendment' => true, 'hint' => 'Statut nie określa trybu dla poprawek. Przyjęto zwykłą większość.']),
            'proceduralne' => $make('Sprawa proceduralna lub porządkowa', 'Regulamin Rady Reprezentantów', ['question' => 'Czy przyjąć wniosek?']),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function forMode(?string $mode): array
    {
        return $mode === Settings::MODE_RADA ? self::rada() : self::zjazd();
    }

    /** @return array<string, mixed> */
    public static function describe(string $type, ?string $mode): array
    {
        return match ($type) {
            self::PRESENCE => ['name' => 'Sprawdzenie obecności', 'basis' => '§ 7 ust. 2 Regulaminu Zjazdu', 'rule' => 'obecnosc'],
            self::CIRCULATION => ['name' => 'Głosowanie obiegowe nad stanowiskiem', 'basis' => '§ 40 ust. 5 Statutu, § 7 Regulaminu Rady Reprezentantów', 'rule' => 'razem'],
            self::CIRCULATION_AMENDMENT => ['name' => 'Głosowanie obiegowe nad poprawkami', 'basis' => '§ 40 ust. 5 Statutu (stosowany odpowiednio)', 'rule' => 'razem'],
            default => self::forMode($mode)[$type] ?? ['name' => 'Głosowanie', 'basis' => '', 'rule' => 'razem'],
        };
    }

    public static function majority(string $rule): int
    {
        return match ($rule) {
            'izby' => self::MAJORITY_IZBY_SIMPLE,
            'izby23' => self::MAJORITY_IZBY_TWO_THIRDS,
            'tajne' => self::MAJORITY_SECRET_REQUEST,
            default => IMajorityType::MAJORITY_TYPE_SIMPLE,
        };
    }

    public static function majorityName(VotingBlock $voting): string
    {
        // The name of the built-in one follows the language of the site; protocols are always Polish
        return $voting->majorityType === IMajorityType::MAJORITY_TYPE_SIMPLE ? 'Zwykła większość głosów, liczona łącznie' : $voting->getMajorityType()::getName();
    }

    public static function needsQuorum(string $rule): bool
    {
        return in_array($rule, ['izby', 'izby23'], true);
    }

    /** Only what is decided for good has to be preceded by a presence check of its own */
    public static function needsFreshPresence(string $rule): bool
    {
        return self::needsQuorum($rule);
    }
}
