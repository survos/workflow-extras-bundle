<?php

declare(strict_types=1);

namespace Survos\WorkflowExtrasBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\WorkflowExtrasBundle\Service\WorkflowCatalog;
use Survos\WorkflowExtrasBundle\Twig\Components\WorkflowMarking;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\Metadata\InMemoryMetadataStore;
use Symfony\Component\Workflow\StateMachine;
use Symfony\Component\Workflow\Transition;

final class WorkflowMarkingTest extends TestCase
{
    public function testTransitionsAreListedOnceWithWhyTheyAreBlocked(): void
    {
        $component = $this->component('active');
        $rows = array_column($component->getTransitions(), null, 'name');

        self::assertSame(['activate', 'score', 'pause', 'resume'], array_keys($rows), 'pause has two from places and is listed once');
        self::assertTrue($rows['score']['enabled']);
        self::assertTrue($rows['score']['async']);
        self::assertTrue($rows['pause']['enabled']);
        self::assertFalse($rows['resume']['enabled']);
        self::assertSame(['Available from: paused'], $rows['resume']['blockers']);
        self::assertSame('Score it', $rows['score']['description']);
    }

    public function testPlacesMarkTheCurrentOneAndOnlyRealArrows(): void
    {
        $places = array_column($this->component('active')->getPlaces(), null, 'name');

        self::assertTrue($places['active']['current']);
        self::assertTrue($places['draft']['flowsToNext'], 'activate goes from draft to active');
        self::assertTrue($places['active']['flowsToNext'], 'pause goes from active to paused');
        self::assertFalse($places['paused']['flowsToNext'], 'the last place');
    }

    public function testASubjectWithoutWorkflowRendersNothing(): void
    {
        $component = $this->component('active');
        $component->subject = new \stdClass();

        self::assertFalse($component->hasWorkflow());
        self::assertFalse($component->canApply(), 'no Doctrine identifier without a manager');
    }

    private function component(string $marking): WorkflowMarking
    {
        $score = new Transition('score', 'active', 'active');
        $transitions = [new Transition('activate', 'draft', 'active'), $score, new Transition('pause', 'active', 'paused'),
            new Transition('pause', 'draft', 'paused'), new Transition('resume', 'paused', 'active')];
        $metadata = new \SplObjectStorage();
        $metadata[$score] = ['async' => true, 'description' => 'Score it'];
        $workflow = new StateMachine(new Definition(['draft', 'active', 'paused'], $transitions, 'draft', new InMemoryMetadataStore(transitionsMetadata: $metadata)),
            new MethodMarkingStore(true, 'marking'), new EventDispatcher(), 'interest');
        $catalog = new WorkflowCatalog(new ServiceLocator(['interest' => static fn () => $workflow]), ['interest' => ['supports' => [MarkingSubject::class]]]);

        $component = new WorkflowMarking($catalog);
        $component->subject = new MarkingSubject($marking);

        return $component;
    }
}

final class MarkingSubject
{
    public function __construct(public string $marking)
    {
    }
}
