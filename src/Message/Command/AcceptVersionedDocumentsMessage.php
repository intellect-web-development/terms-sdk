<?php

declare(strict_types=1);

namespace IWD\TermsSdk\Message\Command;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Команда продукта сервису Terms: принять за пользователя показанные версии документов с указанными кодами
 * (например, документы регистрации). Продукт сам решает, какие коды принимать.
 */
#[AsMessage(
    transport: 'terms-commands-transport',
    serializedTypeName: 'terms.command.acceptDocuments.v2',
)]
readonly class AcceptVersionedDocumentsMessage
{
    /**
     * @param int          $userId                Идентификатор пользователя в продукте
     * @param string       $userAgent             User-Agent, попадает в журнал акцептов
     * @param string       $ip                    IP, попадает в журнал акцептов
     * @param list<string> $codes                 Коды документов, показанные версии которых принимаются
     * @param string       $integrationSystemCode Код системы-отправителя (APP_SLUG), по нему Terms находит Customer
     * @param array<string, int> $expectedVersions Показанные редакции по кодам
     */
    public function __construct(
        public int $userId,
        public string $userAgent,
        public string $ip,
        public array $codes,
        public string $integrationSystemCode,
        public array $expectedVersions,
    ) {
        if ([] === $codes || !array_is_list($codes) || count($codes) !== count($expectedVersions)) {
            throw new \InvalidArgumentException('Для каждого документа нужна одна редакция.');
        }
        $seen = [];
        foreach ($codes as $code) {
            if (!is_string($code) || 1 !== preg_match('/^[a-z0-9_]{1,64}$/D', $code) || isset($seen[$code])
                || !is_int($expectedVersions[$code] ?? null) || $expectedVersions[$code] < 1) {
                throw new \InvalidArgumentException('Проверьте коды и номера редакций.');
            }
            $seen[$code] = true;
        }
    }
}
