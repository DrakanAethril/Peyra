<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Exam\ExamExtension;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ExamExtension> */
final class ExamExtensionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamExtension::class);
    }
}
