<?php

namespace App\Services\Certificates;

class DnsTxtRecordResolver
{
    /**
     * @return array<int, string>
     */
    public function records(string $recordName): array
    {
        $records = dns_get_record($recordName, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        $values = [];

        foreach ($records as $record) {
            if (is_string($record['txt'] ?? null)) {
                $values[] = $record['txt'];

                continue;
            }

            if (is_array($record['entries'] ?? null)) {
                $values[] = implode('', $record['entries']);
            }
        }

        return array_values(array_unique($values));
    }
}
