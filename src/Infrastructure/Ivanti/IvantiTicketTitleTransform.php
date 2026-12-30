<?php

/**
 * UXConnector plugin for GLPI
 *
 * @copyright HELPLINE
 * @license   GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use GlpiPlugin\Uxconnector\Application\Sync\Transform\FieldTransformInterface;

/** Keep the operator-facing Ivanti reference searchable alongside the original subject. */
final class IvantiTicketTitleTransform implements FieldTransformInterface
{
    public function __construct(private readonly bool $serviceRequest)
    {
    }

    public function name(): string
    {
        return $this->serviceRequest ? 'ivanti_request_title' : 'ivanti_incident_title';
    }

    public function apply(mixed $value): string
    {
        $subject = is_array($value) && is_string($value['Subject'] ?? null) ? trim(strip_tags($value['Subject'])) : '';
        if ($subject === '') {
            throw new \UnexpectedValueException('Missing Ivanti ticket subject.');
        }
        $number = $value[$this->serviceRequest ? 'ServiceReqNumber' : 'IncidentNumber'] ?? null;
        if ((!is_int($number) && !is_string($number)) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,63}$/D', (string) $number)) {
            throw new \UnexpectedValueException('Missing or invalid Ivanti ticket number.');
        }

        $kind = $this->serviceRequest ? 'SR' : 'INC';
        return mb_substr(sprintf('[Ivanti %s %s] %s', $kind, $number, $subject), 0, 255, 'UTF-8');
    }
}
