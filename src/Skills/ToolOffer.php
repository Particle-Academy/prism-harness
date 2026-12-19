<?php

declare(strict_types=1);

namespace Prism\Harness\Skills;

use Prism\Prism\Tool;

/**
 * One run's tool offer, as it changes when a skill it reads brings tools in
 * (G-391.4).
 *
 * NOT A GRANT. The run resolves its WHOLE offer once, at start, through the
 * one pipeline every tool goes through (mode ceiling, caller narrowing,
 * approval gating, authorisation, approval scope, cancel guard). The tools
 * its mode's skills declare are then HELD BACK from that offer, and a
 * successful `skill_read` of a skill brings that skill's held-back tools
 * into the next request. Nothing outside the resolved offer can ever be
 * activated: a declared name is matched EXACTLY against the names the
 * pipeline produced, so a skill declaring a tool the run was never
 * authorised for, or a padded or look-alike name, activates nothing.
 *
 * A resume of a parked step releases a held-back tool only when one of the
 * skills THIS runtime declares for it was read in the parking chain, with
 * the declaration it has here: what the parking runtime offered never
 * releases it by itself, and neither does a skill this runtime does not
 * declare for it, or declares differently.
 *
 * @internal
 */
final class ToolOffer
{
    /** @var list<Tool> the whole resolved offer, in pipeline order */
    private array $all = [];

    /** @var array<string, list<string>> by skill: the held-back names reading it activates */
    private array $bySkill = [];

    /** @var array<string, true> held-back names */
    private array $held = [];

    /** @var array<string, true> held-back names the run offers now */
    private array $applied = [];

    /** @var array<string, true> skills read since the last boundary */
    private array $read = [];

    /**
     * Settle the offer once the pipeline has resolved it.
     *
     * @param  list<Tool>  $resolved  the pipeline's output
     * @param  array<string, list<string>>  $declared  by mode skill: the names it declares
     * @param  bool  $resumed  the offer was scoped to a parked step's stored offer
     * @param  list<string>  $readAtPark  the skills read in that step's parking chain that release here
     * @return list<Tool> what the first request offers
     */
    public function settle(array $resolved, array $declared, bool $resumed, array $readAtPark = []): array
    {
        $this->all = $resolved;
        $names = array_map(static fn (Tool $tool): string => $tool->name(), $resolved);
        foreach ($declared as $skill => $tools) {
            // skill_read itself is never held back: it is how a skill is read.
            $kept = array_values(array_filter($tools, static fn (string $name): bool => $name !== 'skill_read' && in_array($name, $names, true)));
            if ($kept === []) {
                continue;
            }
            $this->bySkill[$skill] = $kept;
            foreach ($kept as $name) {
                $this->held[$name] = true;
                if ($resumed && in_array($skill, $readAtPark, true)) {
                    $this->applied[$name] = true;
                }
            }
        }

        return $this->current();
    }

    /** A `skill_read` of `$skill` succeeded in this run. */
    public function read(string $skill): void
    {
        if (isset($this->bySkill[$skill])) {
            $this->read[$skill] = true;
        }
    }

    /**
     * Bring the tools of the skills read since the last boundary into the
     * offer. What each newly activated, by skill; empty when nothing changed.
     *
     * @return array<string, list<string>>
     */
    public function apply(): array
    {
        $activated = [];
        foreach (array_keys($this->read) as $skill) {
            $new = array_values(array_filter($this->bySkill[$skill], fn (string $name): bool => ! isset($this->applied[$name])));
            foreach ($new as $name) {
                $this->applied[$name] = true;
            }
            if ($new !== []) {
                $activated[$skill] = $new;
            }
        }
        $this->read = [];

        return $activated;
    }

    /**
     * What the run offers now: the resolved offer without the held-back
     * tools no skill read has activated.
     *
     * @return list<Tool>
     */
    public function current(): array
    {
        return array_values(array_filter($this->all,
            fn (Tool $tool): bool => ! isset($this->held[$tool->name()]) || isset($this->applied[$tool->name()])));
    }
}
