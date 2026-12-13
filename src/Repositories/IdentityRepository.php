<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Внешние аккаунты игроков (VK ID, Яндекс ID): провайдер + его идентификатор → игрок. */
final class IdentityRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function find(string $provider, string $subject): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM user_identities WHERE provider = :p AND subject = :s');
        $stmt->execute(['p' => $provider, 's' => $subject]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function link(string $provider, string $subject, int $userId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_identities (provider, subject, user_id) VALUES (:p, :s, :u)
             ON CONFLICT (provider, subject) DO NOTHING'
        );
        $stmt->execute(['p' => $provider, 's' => $subject, 'u' => $userId]);
    }

    /** @return list<string> */
    public function providersOf(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT provider FROM user_identities WHERE user_id = :u ORDER BY provider');
        $stmt->execute(['u' => $userId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }
}
