<?php

declare(strict_types=1);

namespace DoctrineNativeLazyObjectReproducer;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeLazyObjectUnitOfWorkTest extends TestCase
{
    #[DataProvider('nativeLazyObjectModes')]
    public function testManagedAssociationTargetIsEitherUninitializedOrSnapshotted(bool $nativeLazyObjects): void
    {
        $entityManager = $this->createEntityManager($nativeLazyObjects);
        $this->createSchema($entityManager, [OneToOneOwner::class, OneToOneTargetWithoutLazyFields::class]);

        $target = new OneToOneTargetWithoutLazyFields(1);
        $owner = new OneToOneOwner(1, $target);

        $entityManager->persist($owner);
        $entityManager->flush();
        $entityManager->clear();

        $owner = $entityManager->find(OneToOneOwner::class, 1);
        self::assertInstanceOf(OneToOneOwner::class, $owner);

        $target = $owner->target();
        self::assertInstanceOf(OneToOneTargetWithoutLazyFields::class, $target);
        self::assertTrue($entityManager->contains($target));

        $unitOfWork = $entityManager->getUnitOfWork();
        $isUninitialized = $unitOfWork->isUninitializedObject($target);
        $originalData = $unitOfWork->getOriginalEntityData($target);

        self::assertTrue(
            $isUninitialized || $originalData !== [],
            sprintf(
                'A managed association target must not be initialized with an empty UnitOfWork original-data snapshot. nativeLazyObjects=%s, class=%s',
                $nativeLazyObjects ? 'true' : 'false',
                $target::class,
            ),
        );
    }

    #[DataProvider('nativeLazyObjectModes')]
    public function testScalarChangeIsPersistedAfterLazyReferenceInitialization(bool $nativeLazyObjects): void
    {
        $entityManager = $this->createEntityManager($nativeLazyObjects);
        $this->createSchema($entityManager, [ScalarTarget::class]);

        $target = new ScalarTarget(1, 'old name');

        $entityManager->persist($target);
        $entityManager->flush();
        $entityManager->clear();

        $target = $entityManager->getReference(ScalarTarget::class, 1);

        self::assertTrue($entityManager->getUnitOfWork()->isUninitializedObject($target));
        self::assertSame([], $entityManager->getUnitOfWork()->getOriginalEntityData($target));

        if ($nativeLazyObjects) {
            $entityManager->getClassMetadata(ScalarTarget::class)->reflClass->markLazyObjectAsInitialized($target);

            self::assertFalse($entityManager->getUnitOfWork()->isUninitializedObject($target));
            self::assertSame([], $entityManager->getUnitOfWork()->getOriginalEntityData($target));
        }

        $target->rename('new name');
        $entityManager->flush();
        $entityManager->clear();

        $name = $entityManager->getConnection()->fetchOne('SELECT name FROM scalar_targets WHERE id = 1');

        self::assertSame(
            'new name',
            $name,
            sprintf(
                'The scalar change should be persisted after mutating a managed initialized entity. nativeLazyObjects=%s',
                $nativeLazyObjects ? 'true' : 'false',
            ),
        );
    }

    /**
     * @return iterable<string, array{nativeLazyObjects: bool}>
     */
    public static function nativeLazyObjectModes(): iterable
    {
        yield 'native lazy objects enabled' => ['nativeLazyObjects' => true];
        yield 'native lazy objects disabled' => ['nativeLazyObjects' => false];
    }

    /**
     * @param list<class-string> $entityClasses
     */
    private function createSchema(EntityManagerInterface $entityManager, array $entityClasses): void
    {
        $metadata = array_map(
            static fn (string $entityClass) => $entityManager->getClassMetadata($entityClass),
            $entityClasses,
        );

        new SchemaTool($entityManager)->createSchema($metadata);
    }

    private function createEntityManager(bool $nativeLazyObjects): EntityManagerInterface
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__], true);
        $config->enableNativeLazyObjects($nativeLazyObjects);

        if (!$nativeLazyObjects) {
            $proxyDir = sys_get_temp_dir() . '/doctrine-native-lazy-reproducer-proxies';

            if (!is_dir($proxyDir) && !mkdir($proxyDir, 0777, true) && !is_dir($proxyDir)) {
                throw new \RuntimeException(sprintf('Unable to create proxy dir "%s".', $proxyDir));
            }

            $config->setProxyDir($proxyDir);
            $config->setProxyNamespace('DoctrineProxies');
            $config->setAutoGenerateProxyClasses(true);
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);

        return new EntityManager($connection, $config);
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'one_to_one_owners')]
class OneToOneOwner
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\OneToOne(targetEntity: OneToOneTargetWithoutLazyFields::class, inversedBy: 'owner', cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'target_id', referencedColumnName: 'id', nullable: false)]
    private OneToOneTargetWithoutLazyFields $target;

    public function __construct(int $id, OneToOneTargetWithoutLazyFields $target)
    {
        $this->id = $id;
        $this->target = $target;
    }

    public function target(): OneToOneTargetWithoutLazyFields
    {
        return $this->target;
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'one_to_one_targets_without_lazy_fields')]
class OneToOneTargetWithoutLazyFields
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\OneToOne(targetEntity: OneToOneOwner::class, mappedBy: 'target')]
    private ?OneToOneOwner $owner = null;

    public function __construct(int $id)
    {
        $this->id = $id;
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'scalar_targets')]
class ScalarTarget
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\Column(type: 'string', length: 255)]
    private string $name;

    public function __construct(int $id, string $name)
    {
        $this->id = $id;
        $this->name = $name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }
}
