<?php

declare(strict_types=1);

namespace Survos\WorkflowExtrasBundle\Twig\Components;

use Doctrine\Persistence\ManagerRegistry;
use Survos\WorkflowExtrasBundle\Service\WorkflowCatalog;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * An entity's place in its workflow, with a button for each transition it can take.
 *
 *     <twig:workflow:marking :subject="interest"/>
 *     <twig:workflow:marking :subject="bill" layout="table" :showSteps="true"/>
 *     <twig:workflow:marking :subject="interest" :sync="false"/>   (queue async transitions even in debug)
 *
 * Ported from state-bundle's state:workflow-marking, without its force-place control,
 * pending steps and global keys. The buttons post to the survos_workflow_extras_apply route.
 */
#[AsTwigComponent('workflow:marking', template: '@SurvosWorkflowExtras/components/marking.html.twig')]
final class WorkflowMarking
{
    public object $subject;

    /** The workflow name; needed only when several workflows support the subject's class. */
    public ?string $workflow = null;

    /** inline: badge and buttons. table: every transition, with its description and why it is blocked. */
    public string $layout = 'inline';

    /** Show the transitions the current place does not allow, dimmed, with the reason on hover. */
    public bool $showBlocked = true;

    /** Show every place in order, with the current one marked. */
    public bool $showSteps = false;

    /** false shows the badge only, as in a list row or a search hit. */
    public bool $showTransitions = true;

    /**
     * Run every transition in the request, async ones included, so its work shows in the profiler.
     * Defaults to on in debug, off otherwise (async transitions are then queued).
     */
    public ?bool $sync = null;

    /** Where to go after a transition; defaults to the page the button was on. */
    public ?string $redirectUrl = null;

    public function __construct(
        private readonly WorkflowCatalog $catalog,
        private readonly ?ManagerRegistry $doctrine = null,
        #[Autowire('%kernel.debug%')] private readonly bool $debug = false,
    ) {
    }

    public function runsNow(): bool
    {
        return $this->sync ?? $this->debug;
    }

    /** No workflow supports the subject: the template renders nothing instead of failing. */
    public function hasWorkflow(): bool
    {
        return null !== $this->workflowName();
    }

    public function getWorkflowName(): string
    {
        return $this->workflowName() ?? throw new \LogicException(sprintf('No workflow supports %s.', $this->subject::class));
    }

    /** Buttons need a Doctrine identifier for the apply route to load the subject again. */
    public function canApply(): bool
    {
        return null !== $this->getEntityId();
    }

    public function getEntityId(): int|string|null
    {
        $manager = $this->doctrine?->getManagerForClass($this->subject::class);
        if (null === $manager) {
            return null;
        }
        $ids = $manager->getClassMetadata($this->subject::class)->getIdentifierValues($this->subject);

        return 1 === count($ids) ? reset($ids) : null;
    }

    /** @return list<string> */
    public function getMarking(): array
    {
        return array_map('strval', array_keys($this->get()->getMarking($this->subject)->getPlaces()));
    }

    /** @return array<string, mixed> metadata of the first current place */
    public function getPlaceMeta(): array
    {
        $place = $this->getMarking()[0] ?? null;

        return null === $place ? [] : $this->get()->getMetadataStore()->getPlaceMetadata($place);
    }

    /**
     * One row per transition name: a state machine repeats a transition once per `from` place.
     *
     * @return list<array{name: string, label: string, description: ?string, enabled: bool, async: bool, blockers: list<string>}>
     */
    public function getTransitions(): array
    {
        $workflow = $this->get();
        $store = $workflow->getMetadataStore();
        $enabled = [];
        foreach ($workflow->getEnabledTransitions($this->subject) as $transition) {
            $enabled[$transition->getName()] = true;
        }
        $froms = [];
        foreach ($workflow->getDefinition()->getTransitions() as $transition) {
            foreach ($transition->getFroms() as $from) {
                $froms[$transition->getName()][$from] = $from;
            }
        }

        $rows = [];
        foreach ($workflow->getDefinition()->getTransitions() as $transition) {
            $name = $transition->getName();
            if (isset($rows[$name])) {
                continue;
            }
            $meta = $store->getTransitionMetadata($transition);
            $blockers = [];
            if (!isset($enabled[$name])) {
                // Only for blocked transitions: this runs the guards again.
                foreach ($workflow->buildTransitionBlockerList($this->subject, $name) as $blocker) {
                    $blockers[] = TransitionBlocker::BLOCKED_BY_MARKING === $blocker->getCode()
                        ? 'Available from: '.implode(', ', $froms[$name] ?? [])
                        : $blocker->getMessage();
                }
            }
            $rows[$name] = [
                'name' => $name,
                'label' => is_string($meta['label'] ?? null) ? $meta['label'] : ucfirst(str_replace('_', ' ', $name)),
                'description' => is_string($meta['description'] ?? null) ? $meta['description'] : null,
                'enabled' => isset($enabled[$name]),
                'async' => true === ($meta['async'] ?? false),
                'blockers' => $blockers,
            ];
        }

        return array_values($rows);
    }

    /**
     * Every place in definition order. An arrow joins two places only when a transition connects them:
     * the place list is a declaration order, not a path.
     *
     * @return list<array{name: string, label: string, description: ?string, current: bool, flowsToNext: bool}>
     */
    public function getPlaces(): array
    {
        $definition = $this->get()->getDefinition();
        $store = $definition->getMetadataStore();
        $marking = $this->getMarking();
        $edges = [];
        foreach ($definition->getTransitions() as $transition) {
            foreach ($transition->getFroms() as $from) {
                foreach ($transition->getTos() as $to) {
                    $edges[$from."\0".$to] = true;
                }
            }
        }
        $places = array_values($definition->getPlaces());
        $rows = [];
        foreach ($places as $i => $place) {
            $meta = $store->getPlaceMetadata($place);
            $next = $places[$i + 1] ?? null;
            $rows[] = [
                'name' => $place,
                'label' => is_string($meta['label'] ?? null) ? $meta['label'] : $place,
                'description' => is_string($meta['description'] ?? null) ? $meta['description'] : null,
                'current' => in_array($place, $marking, true),
                'flowsToNext' => null !== $next && isset($edges[$place."\0".$next]),
            ];
        }

        return $rows;
    }

    private function get(): WorkflowInterface
    {
        return $this->catalog->get($this->getWorkflowName());
    }

    private function workflowName(): ?string
    {
        $names = $this->catalog->forClass($this->subject::class);
        if (null !== $this->workflow) {
            return in_array($this->workflow, $names, true) ? $this->workflow : null;
        }

        return $names[0] ?? null;
    }
}
