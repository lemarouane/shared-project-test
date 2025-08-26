<?php

namespace App\Controller;

use App\Repository\SoutenanceHabilitationRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

class ApiController extends AbstractController
{
    #[Route('/api/soutenance-dates', name: 'api_soutenance_dates', methods: ['GET'])]
    public function getSoutenanceDates(SoutenanceHabilitationRepository $soutenanceRepository): JsonResponse
    {
        $soutenances = $soutenanceRepository->findBy(['status' => 'Validée']);
        $dates = array_map(function ($soutenance) {
            return $soutenance->getDate() ? $soutenance->getDate()->format('Y-m-d') : null;
        }, $soutenances);
        $dates = array_filter($dates); // Remove null dates

        return new JsonResponse(array_unique($dates));
    }
}