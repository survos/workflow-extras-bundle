<?php

declare(strict_types=1);

namespace Survos\WorkflowExtrasBundle\Controller;

use Doctrine\Persistence\ManagerRegistry;
use Survos\WorkflowExtrasBundle\Contract\TransitionExecutorInterface;
use Survos\WorkflowExtrasBundle\Service\TransitionGroups;
use Survos\WorkflowExtrasBundle\Service\WorkflowCatalog;
use Survos\WorkflowExtrasBundle\Service\WorkflowGraphvizDumper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Workflow\Marking;
use Twig\Environment;

/**
 * The workflow explorer, and the route the workflow:marking buttons post to. Routed under
 * `survos_workflow_extras.route_prefix` (default /workflow); `routes_enabled: false` turns both off.
 */
#[AsController]
final readonly class WorkflowController
{
    public function __construct(
        private WorkflowCatalog $catalog,
        private ?Environment $twig = null,
        private ?RouterInterface $router = null,
        private ?TransitionExecutorInterface $executor = null,
        private ?ManagerRegistry $doctrine = null,
        private ?CsrfTokenManagerInterface $csrf = null,
        private ?AuthorizationCheckerInterface $authorization = null,
        #[Autowire('%kernel.debug%')] private bool $debug = false,
    ) {
    }

    #[Route('/{flowCode}', name: 'survos_workflow_extras', methods: ['GET'])]
    public function show(string $flowCode): Response
    {
        $twig = $this->twig ?? throw new \LogicException('The workflow explorer needs Twig: composer require symfony/twig-bundle.');
        $definition = $this->catalog->all()[$flowCode] ?? throw new NotFoundHttpException('Unknown workflow.');
        $workflow = $this->catalog->get($flowCode);
        $dumper = new WorkflowGraphvizDumper();

        return new Response($twig->render('@SurvosWorkflowExtras/workflow.html.twig', [
            'flowCode' => $flowCode,
            'workflow' => $workflow,
            'definition' => $workflow->getDefinition(),
            'transitionGroups' => (new TransitionGroups())->forWorkflow($workflow),
            'classes' => $definition['supports'],
            'entities' => array_map(self::describe(...), $definition['supports']),
            'entity' => null,
            'commandRouteExists' => null !== $this->router?->getRouteCollection()->get('survos_command'),
            'digraph' => $dumper->dump($workflow->getDefinition(), new Marking(array_fill_keys($workflow->getDefinition()->getInitialPlaces(), 1)), [
                'graph' => ['bgcolor' => 'transparent', 'rankdir' => 'TB', 'pad' => '0.35', 'nodesep' => '0.45', 'ranksep' => '0.65'],
                'node' => ['fontsize' => '13', 'fontname' => 'Arial'],
                'edge' => ['color' => '#94a3b8', 'fontcolor' => '#52647a', 'fontsize' => '10'],
            ]),
        ]));
    }

    /**
     * Applies or queues one transition, the way state:iterate does: through the transition executor,
     * so a transition marked async is queued. mode=sync runs it in this request instead.
     * Allowed in debug, otherwise only to ROLE_ADMIN.
     */
    // The id may contain a slash (an OCD id: ocd-bill/<uuid>); the transition is the last segment.
    #[Route('/{flowCode}/apply/{id}/{transition}', name: 'survos_workflow_extras_apply', requirements: ['id' => '.+', 'transition' => '[^/]+'], methods: ['POST'])]
    public function apply(string $flowCode, string $id, string $transition, Request $request): RedirectResponse
    {
        if (!$this->debug && !$this->authorization?->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedHttpException('Applying workflow transitions needs ROLE_ADMIN.');
        }
        if (null === $this->csrf || !$this->csrf->isTokenValid(new CsrfToken('survos_workflow_extras_apply', $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $definition = $this->catalog->all()[$flowCode] ?? throw new NotFoundHttpException('Unknown workflow.');
        $workflow = $this->catalog->get($flowCode);
        [$subject, $manager] = $this->find($definition['supports'], $id) ?? throw new NotFoundHttpException(sprintf('No %s subject with id %s.', $flowCode, $id));
        $executor = $this->executor ?? throw new \LogicException('No transition executor.');

        if (!$workflow->can($subject, $transition)) {
            $message = ['warning', sprintf('"%s" is not possible from the current place.', $transition)];
        } else {
            $sync = 'sync' === $request->request->getString('mode');
            $run = static fn () => $executor->execute($workflow, $subject, $transition);
            $sync ? $executor->synchronously($run) : $run();
            if (!$executor->requiresSavedSubject()) {
                $manager->flush();
            }
            $manager->refresh($subject);
            $queued = !$sync && true === $workflow->getMetadataStore()->getMetadata('async', $this->transitionObject($workflow, $transition));
            $marking = implode(', ', array_keys($workflow->getMarking($subject)->getPlaces()));
            $message = ['success', $queued ? sprintf('Queued "%s".', $transition) : sprintf('Applied "%s": now %s.', $transition, $marking)];
        }
        if ($request->hasSession()) {
            $request->getSession()->getFlashBag()->add(...$message);
        }

        $redirect = $request->request->getString('redirect') ?: (string) $request->headers->get('referer');
        $sameSite = str_starts_with($redirect, '/') && !str_starts_with($redirect, '//') || str_starts_with($redirect, $request->getSchemeAndHttpHost().'/');

        return new RedirectResponse($sameSite ? $redirect : ($this->router?->generate('survos_workflow_extras', ['flowCode' => $flowCode]) ?? '/'));
    }

    /**
     * @param list<class-string> $classes
     *
     * @return array{object, \Doctrine\Persistence\ObjectManager}|null
     */
    private function find(array $classes, string $id): ?array
    {
        foreach ($classes as $class) {
            $manager = $this->doctrine?->getManagerForClass($class);
            if (null !== $manager && null !== $subject = $manager->find($class, $id)) {
                return [$subject, $manager];
            }
        }

        return null;
    }

    private function transitionObject(\Symfony\Component\Workflow\WorkflowInterface $workflow, string $name): ?\Symfony\Component\Workflow\Transition
    {
        foreach ($workflow->getDefinition()->getTransitions() as $transition) {
            if ($transition->getName() === $name) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * The label, description and icon of a supported class, from field-bundle's #[EntityMeta] when it is installed.
     *
     * @return array{class: string, label: string, description: ?string, icon: ?string}
     */
    private static function describe(string $class): array
    {
        $entity = ['class' => $class, 'label' => (new \ReflectionClass($class))->getShortName(), 'description' => null, 'icon' => null];
        $metaClass = 'Survos\\FieldBundle\\Attribute\\EntityMeta';
        if (class_exists($metaClass) && $attribute = (new \ReflectionClass($class))->getAttributes($metaClass)[0] ?? null) {
            $meta = $attribute->newInstance();
            $entity['label'] = $meta->label ?? $entity['label'];
            $entity['description'] = $meta->description ?? null;
            $entity['icon'] = $meta->icon ?? null;
        }

        return $entity;
    }
}
