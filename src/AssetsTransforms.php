<?php

declare(strict_types=1);

namespace StackShift;

trait AssetsTransforms
{
    public function createTransformationV2(string $name, array $definition, bool $eager = false): array
    {
        return $this->request('POST', '/assets/transformations', [
            'name' => $name, 'definition' => $definition, 'eager' => $eager,
        ]);
    }

    public function estimateTransform(string $assetId, string $versionId, array $definition): array
    {
        return $this->request('POST', '/assets/' . rawurlencode($assetId) . '/transforms/estimate', [
            'version_id' => $versionId, 'definition' => $definition,
        ]);
    }

    public function materializeTransform(string $assetId, array $input, ?string $idempotencyKey = null): array
    {
        $headers = $idempotencyKey ? ['Idempotency-Key: ' . $idempotencyKey] : [];
        return $this->request('POST', '/assets/' . rawurlencode($assetId) . '/transforms', $input, $headers);
    }

    public function derivatives(string $assetId): array
    {
        return $this->request('GET', '/assets/' . rawurlencode($assetId) . '/derivatives');
    }

    public function generate(array $input, string $idempotencyKey): array
    {
        return $this->request('POST', '/assets/generations', $input, ['Idempotency-Key: ' . $idempotencyKey]);
    }

    public function automation(): array
    {
        return $this->request('GET', '/assets/automation');
    }
}
