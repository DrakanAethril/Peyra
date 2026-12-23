<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\Preparation\MissionPrelude;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The missions a company's source writes, as the common library holds them (step 12.4): every mission of its parts, each
 * with the template it is played on, what must be done in a dossier before it begins (MissionPrelude) and the door that
 * makes it - the demonstration loader's own (`Demo*::make()`), so that the common mission and its answer key are what
 * development plays, recorded by the version that installs them. It gives none to a class. Beside AnswerKeys because it
 * has answer keys played (AnswerKeyStaysHomeTest).
 *
 * @phpstan-type DeliveredMission array{key: string, title: string, year: bool, make: \Closure(Dossier, string, \DateTimeImmutable): Mission}
 */
final readonly class DeliveredMissions
{
    public function __construct(
        private DemoMission $mission,
        private DemoSageMission $sageMission,
        private DemoPayrollMissions $payrollMissions,
        private DemoYearMissions $yearMissions,
        private DemoSecondYearMissions $secondYearMissions,
        private DemoEInvoicingMissions $eInvoicingMissions,
        private DemoExams $exams,
    ) {
    }

    /**
     * The source's missions, in the order a teacher reads them; a part it lacks or leaves empty has none. The key is the
     * mission's for good (Mission::$deliveredAs): the part it is written in, and its own key there or its title.
     *
     * @return list<DeliveredMission>
     */
    public function of(DossierSource $source): array
    {
        $delivered = [];
        $slug = $source->slug();
        if (null !== $this->part($source, 'mission')) {
            $file = $this->mission->from($source)->file();
            $prelude = new MissionPrelude($file->date, [], $file->behaviour, $file->dueDays);
            $delivered[] = ['key' => $slug.':mission', 'title' => $file->title, 'year' => false, 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->mission->from($source)->make($template, $actor, $file, $now, $prelude)];
            if (null !== $source->file(DemoSageMission::ANSWER)) {
                $delivered[] = ['key' => $slug.':sage', 'title' => DemoSageMission::TITLE, 'year' => false, 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->sageMission->from($source)->make($template, $actor, $file, $now, $prelude)];
            }
        }
        if (null !== $this->part($source, 'payroll_missions')) {
            foreach ($this->payrollMissions->from($source)->file()->missions as $index => $row) {
                $prelude = $this->prelude($source, 'payroll_missions', $index, $row['date'], $row['behaviour'], $row['dueDays']);
                $delivered[] = ['key' => $slug.':payroll:'.$row['key'], 'title' => $row['title'], 'year' => false, 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->payrollMissions->from($source)->make($template, $actor, $row, $now, $prelude)];
            }
        }
        if (null !== $this->part($source, 'year_missions')) {
            foreach ($this->yearMissions->from($source)->file()->missions as $index => $row) {
                $prelude = $this->prelude($source, 'year_missions', $index, null, $row['behaviour'], $row['dueDays']);
                $delivered[] = ['key' => $slug.':year:'.self::slugged($row['title']), 'title' => $row['title'], 'year' => 'year' === $row['template'], 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->yearMissions->from($source)->make($template, $actor, $row, $now, $prelude)];
            }
        }
        if (null !== $this->part($source, 'second_year_missions')) {
            foreach ($this->secondYearMissions->from($source)->file()->missions as $index => $row) {
                $prelude = $this->prelude($source, 'second_year_missions', $index, null, $row['behaviour'], $row['dueDays']);
                $delivered[] = ['key' => $slug.':second-year:'.self::slugged($row['title']), 'title' => $row['title'], 'year' => 'year' === $row['template'], 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->secondYearMissions->from($source)->make($template, $actor, $row, $index, $now, $prelude)];
            }
        }
        if (null !== $this->part($source, 'einvoicing_missions')) {
            $file = $this->eInvoicingMissions->from($source)->file();
            foreach ($file->missions as $row) {
                $prelude = new MissionPrelude(null, [], $row['behaviour'], $row['dueDays']);
                $delivered[] = ['key' => $slug.':einvoicing:'.$row['key'], 'title' => $row['title'], 'year' => true, 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->eInvoicingMissions->from($source)->make($template, $actor, $row, $file->invoice, $now, $prelude)];
            }
        }
        if (null !== $this->part($source, 'exams')) {
            foreach ($this->exams->from($source)->file()->exams as $exam) {
                $row = $exam['mission'];
                $delivered[] = ['key' => $slug.':exam:'.$exam['key'], 'title' => $row['title'], 'year' => 'year' === $exam['template'], 'make' => fn (Dossier $template, string $actor, \DateTimeImmutable $now): Mission => $this->exams->from($source)->make($template, $actor, $row, $now)];
            }
        }

        return $delivered;
    }

    private static function slugged(string $title): string
    {
        return new AsciiSlugger()->slug($title)->lower()->toString();
    }

    /** What the row's `setup` asks, as the file writes it: the mission keeps the words, not what this version reads in them. */
    private function prelude(DossierSource $source, string $part, int $index, ?\DateTimeImmutable $date, AccountingBehaviour $behaviour, int $dueDays): MissionPrelude
    {
        $data = $this->part($source, $part);
        $rows = \is_array($data) ? $data['missions'] ?? null : null;
        $row = \is_array($rows) ? $rows[$index] ?? null : null;
        $setup = \is_array($row) ? $row['setup'] ?? [] : [];

        return new MissionPrelude($date, \is_array($setup) ? array_values($setup) : [], $behaviour, $dueDays);
    }

    /** The part's content; null when the source has none of that name, or leaves it empty (comments alone). */
    private function part(DossierSource $source, string $name): mixed
    {
        return null === $source->file($name.'.yaml') ? null : $source->part($name);
    }
}
