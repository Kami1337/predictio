<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\NoResultsSearchRepository;
use Throwable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MissingRoutesController extends AbstractController
{
    #[Route('/missing-routes', name: 'missing_routes', methods: ['GET'])]
    public function list(Request $request, NoResultsSearchRepository $repository): Response
    {
        $fromCountry = $this->normalizeNullableString($request->query->get('fromCountry'));
        $toCountry = $this->normalizeNullableString($request->query->get('toCountry'));

        $routes = [];
        $countries = [];
        $loadError = null;
        $totalSearches = 0;

        try {
            $routes = $repository->findOrderedBySearchCount($fromCountry, $toCountry);
            $countries = $repository->findDistinctCountries();
            foreach ($routes as $row) {
                $totalSearches += $row['searchCount'];
            }
        } catch (Throwable $exception) {
            $loadError = $exception->getMessage();
        }

        return $this->render('missing_routes/index.html.twig', [
            'routes' => $routes,
            'countries' => $countries,
            'filters' => [
                'fromCountry' => $fromCountry,
                'toCountry' => $toCountry,
            ],
            'stats' => [
                'routeCount' => count($routes),
                'totalSearches' => $totalSearches,
            ],
            'loadError' => $loadError,
        ]);
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $normalized = trim((string) $value);
        return $normalized === '' ? null : $normalized;
    }
}
