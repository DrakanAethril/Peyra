<?php

declare(strict_types=1);

namespace App\Repository\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SocialFilingNature;
use App\Enum\Payroll\SocialFilingStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<SocialFiling>
 */
final class SocialFilingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SocialFiling::class);
    }

    /** @return list<SocialFiling> the DSNs filed for that month, accepted or not, oldest first */
    public function findOfMonth(Dossier $dossier, \DateTimeImmutable $month): array
    {
        return $this->findBy(['dossier' => $dossier, 'nature' => SocialFilingNature::Monthly, 'periodStart' => $month], ['id' => 'ASC']);
    }

    /** @return list<SocialFiling> the events reported - sick leaves, returns, ends of contract -, accepted or not, oldest first */
    public function findEvents(Dossier $dossier): array
    {
        return $this->findBy(['dossier' => $dossier, 'nature' => [SocialFilingNature::SickLeave, SocialFilingNature::EarlyReturn, SocialFilingNature::ContractEnd]], ['id' => 'ASC']);
    }

    public function findOneByNumber(Dossier $dossier, string $number): ?SocialFiling
    {
        return $this->findOneBy(['dossier' => $dossier, 'number' => $number]);
    }

    /** @return list<\DateTimeImmutable> the months a DSN was filed for, accepted or not */
    public function findMonths(Dossier $dossier): array
    {
        /** @var list<array{periodStart: \DateTimeImmutable}> $rows */
        $rows = $this->createQueryBuilder('f')
            ->select('DISTINCT f.periodStart')
            ->where('f.dossier = :dossier')
            ->andWhere('f.nature = :monthly')
            ->setParameter('dossier', $dossier)
            ->setParameter('monthly', SocialFilingNature::Monthly)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'periodStart');
    }

    /** How many filings the dossier made in a year of its dates, whatever their nature: the next number follows. */
    public function countInYear(Dossier $dossier, int $year): int
    {
        return (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->where('f.dossier = :dossier')
            ->andWhere('f.number LIKE :prefix')
            ->setParameter('dossier', $dossier)
            ->setParameter('prefix', \sprintf('DSN-%d-%%', $year))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** How many events the dossier reported, whatever became of them: their rank never starts again. */
    public function countEvents(Dossier $dossier): int
    {
        return (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->where('f.dossier = :dossier')
            ->andWhere('f.nature <> :monthly')
            ->setParameter('dossier', $dossier)
            ->setParameter('monthly', SocialFilingNature::Monthly)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** How many DSNs of a month were filed in the civil month of that day. */
    public function countMonthlyFiledInMonthOf(Dossier $dossier, \DateTimeImmutable $day): int
    {
        return (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->where('f.dossier = :dossier')
            ->andWhere('f.nature = :monthly')
            ->andWhere('f.filedOn >= :from')
            ->andWhere('f.filedOn <= :to')
            ->setParameter('dossier', $dossier)
            ->setParameter('monthly', SocialFilingNature::Monthly)
            ->setParameter('from', $day->modify('first day of this month'), Types::DATE_IMMUTABLE)
            ->setParameter('to', $day->modify('last day of this month'), Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** The number of an accepted filing that declares that employee, null when none does. */
    public function acceptedNumberNaming(Dossier $dossier, string $employeeNumber): ?string
    {
        foreach ($this->findBy(['dossier' => $dossier, 'status' => SocialFilingStatus::Accepted], ['id' => 'ASC']) as $filing) {
            if ($filing->getEmployeeNumber() === $employeeNumber) {
                return $filing->getNumber();
            }
            if (SocialFilingNature::Monthly !== $filing->getNature()) {
                continue;
            }
            foreach ($filing->getMonthlyContent()->individuals as $individual) {
                if ($individual->number === $employeeNumber) {
                    return $filing->getNumber();
                }
            }
        }

        return null;
    }
}
