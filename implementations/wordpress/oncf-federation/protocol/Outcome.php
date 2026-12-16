<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Outcome
{
    public function __construct(public int $http, public \stdClass $body) {}

    public static function make(int $http, string $status, string $code, ?string $id = null): self
    {
        $body = Json::object(['protocol_version' => Config::VERSION, 'status' => $status, 'code' => $code]);
        if (Validation::isUuid($id)) {
            $body->operation_id = $id;
        }
        return new self($http, $body);
    }

    public static function error(int $http, string $code, ?string $id = null): self
    {
        return self::make($http, 'rejected', $code, $id);
    }

    public function terminal(): bool
    {
        return $this->http !== 202 && $this->http !== 429 && $this->http < 500;
    }

    public function record(): \stdClass
    {
        $minimal = new \stdClass();
        foreach (['protocol_version', 'status', 'code', 'operation_id', 'request_operation_id', 'requesting_domain', 'responding_domain', 'request_state', 'expires_at', 'approved_at', 'decided_at', 'agreement_id', 'relationship_id', 'retry_after'] as $field) {
            if (property_exists($this->body, $field)) {
                $minimal->{$field} = $this->body->{$field};
            }
        }
        if (isset($this->body->details->expected_sequence)) {
            $minimal->details = Json::object(['expected_sequence' => $this->body->details->expected_sequence]);
        }
        return Json::object(['http' => $this->http, 'body' => $minimal]);
    }

    public static function from(\stdClass $record): self
    {
        return new self($record->http, Json::copy($record->body));
    }
}
