<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

/**
 * Providers the site cannot use right now for a reason someone has to fix: a rejected key or a spent quota.
 * Shown on every Translator page in the control panel.
 */
final class ProviderAlerts
{
    public function __construct(
        private readonly MachineTranslationProviderResolver $resolver,
        private readonly ProviderCircuit $circuit
    ) {
    }

    /**
     * @return array<int, array{id:string, name:string, reason:string, message:string, until:int}>
     */
    public function all(): array
    {
        $out = [];

        foreach ($this->resolver->providers() as $provider) {
            if (! $provider->isAvailable()) {
                continue;
            }

            $id     = $provider->getId();
            $reason = $this->circuit->reason($id);

            if (! in_array($reason, [ProviderError::AUTH, ProviderError::QUOTA], true)) {
                continue;
            }

            $name = $provider->getLabel();

            $out[] = [
                'id'      => $id,
                'name'    => $name,
                'reason'  => $reason,
                'until'   => (int) ($this->circuit->openAll([$id])[$id]['until'] ?? 0),
                'message' => $reason === ProviderError::AUTH
                    ? "{$name} rejected the API key. Check that it is correct, active and not expired. Pages are left untranslated until it works."
                    : "{$name} has run out of quota or credits. Add credit or raise the limit. New text is not translated until then; stored translations are still served.",
            ];
        }

        return $out;
    }
}
