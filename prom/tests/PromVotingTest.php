<?php

namespace Tests\Unit;

use app\models\db\IMotion;
use app\plugins\prom\{Circulation, IzbyHalfQuorum, IzbySimpleMajority, IzbyThirdQuorum, IzbyTwoThirdsMajority, PromVotingData, Settings, VoteTypes};
use Tests\Support\Helper\TestBase;

class PromVotingTest extends TestBase
{
    private static function data(array $first, array $second): PromVotingData
    {
        $data = new PromVotingData(null);
        foreach (['Izba Pierwsza' => $first, 'Izba Druga' => $second] as $izba => [$yes, $no, $abstention]) {
            $data->izby[$izba] = ['yes' => $yes, 'no' => $no, 'abstention' => $abstention];
        }
        return $data;
    }

    public function testSimpleMajorityNeedsBothChambers(): void
    {
        $type = new IzbySimpleMajority();
        $this->assertSame(IMotion::STATUS_ACCEPTED, $type->calculateResult(self::data([8, 4, 0], [20, 10, 0])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([2, 10, 0], [28, 2, 0])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([28, 2, 0], [2, 10, 0])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([10, 2, 0], [15, 15, 0])));
        $this->assertSame(IMotion::STATUS_ACCEPTED, $type->calculateResult(self::data([2, 1, 9], [1, 0, 29])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(new PromVotingData(null)));
    }

    public function testTwoThirdsNeedsBothChambers(): void
    {
        $type = new IzbyTwoThirdsMajority();
        $this->assertSame(IMotion::STATUS_ACCEPTED, $type->calculateResult(self::data([8, 4, 0], [20, 10, 0])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([8, 4, 0], [19, 11, 0])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([0, 0, 12], [0, 0, 30])));
        // Abstentions are votes cast: 8 of 12 is enough, 8 of 13 is not
        $this->assertSame(IMotion::STATUS_ACCEPTED, $type->calculateResult(self::data([8, 2, 2], [20, 0, 10])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([8, 4, 1], [20, 10, 0])));
        $this->assertSame(IMotion::STATUS_REJECTED, $type->calculateResult(self::data([8, 0, 0], [19, 0, 11])));
    }

    public function testQuorumThresholds(): void
    {
        $this->assertSame([7, 16, 1, 1], array_map([IzbyHalfQuorum::class, 'threshold'], [12, 30, 1, 0]));
        $this->assertSame([4, 10, 5, 1], array_map([IzbyThirdQuorum::class, 'threshold'], [12, 30, 13, 0]));
    }

    public function testRulesOfVoteTypes(): void
    {
        $types = VoteTypes::forMode(Settings::MODE_ZJAZD);
        $expected = ['uchwala' => 'izby', 'poprawka' => 'izby', 'statut' => 'izby23', 'rozwiazanie' => 'izby23', 'wykluczenie' => 'izby23', 'przerwa' => 'razem', 'porzadek' => 'razem', 'glosowanie_tajne' => 'tajne'];
        foreach ($expected as $type => $rule) {
            $this->assertSame($rule, $types[$type]['rule'], $type);
        }
        // § 29 ust. 3: the lower quorum of the second date does not apply to these two
        $strict = array_keys(array_filter($types, fn (array $type): bool => $type['strict'] ?? false));
        sort($strict);
        $this->assertSame(['rozwiazanie', 'statut'], $strict);
        foreach (VoteTypes::forMode(Settings::MODE_RADA) as $name => $type) {
            $this->assertStringStartsNotWith('izby', $type['rule'], $name);
        }
    }

    public function testFinalVotingTakesFiveFullDays(): void
    {
        $noon = (new \DateTimeImmutable('2027-03-25 12:00', Circulation::timezone()))->getTimestamp();
        // Across the change to summer time on 28 March
        $this->assertSame('30.03.2027, 23:59', Circulation::format(Circulation::earliestFinalEnd($noon)));
        $this->assertSame(Circulation::endOfDay('2027-03-30'), Circulation::earliestFinalEnd($noon));
    }
}
