<?php

namespace App\Form;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Champs communs factorisés entre les formulaires d'inscription Solo, DUO et TRIO.
 */
final class CoureurFormSupport
{
    /**
     * @return array<string, int>
     */
    public static function buildAnneeChoices(): array
    {
        $anneeCourante = (int) date('Y');
        $annees = [];
        for ($age = 3; $age <= 90; ++$age) {
            $anneeOption = $anneeCourante - $age;
            $annees[(string) $anneeOption] = $anneeOption;
        }

        return $annees;
    }

    /**
     * @param list<string> $coursesDisponibles
     * @return array<string, string>
     */
    public static function buildCoursesChoices(array $coursesDisponibles): array
    {
        $choices = [];
        foreach ($coursesDisponibles as $nomCourse) {
            $choices[$nomCourse] = $nomCourse;
        }

        return $choices;
    }

    public static function addDossardField(FormBuilderInterface $builder): void
    {
        $builder->add('dossard', IntegerType::class, [
            'label' => 'Numéro de dossard',
            'attr' => [
                'min' => 1,
                'placeholder' => 'Ex. 342',
                'autocomplete' => 'off',
            ],
        ]);
    }

    public static function addIdentiteFields(FormBuilderInterface $builder): void
    {
        $builder
            ->add('nom', TextType::class, [
                'label' => 'Nom',
                'attr' => [
                    'maxlength' => 40,
                    'placeholder' => 'DUPONT',
                    'autocomplete' => 'off',
                ],
            ])
            ->add('prenom', TextType::class, [
                'label' => 'Prénom',
                'attr' => [
                    'maxlength' => 40,
                    'placeholder' => 'JEAN',
                    'autocomplete' => 'off',
                ],
            ])
            ->add('sexe', ChoiceType::class, [
                'label' => 'Sexe',
                'placeholder' => 'Choisir…',
                'choices' => [
                    'Homme (H)' => 'H',
                    'Femme (F)' => 'F',
                ],
            ])
            ->add('annee', ChoiceType::class, [
                'label' => 'Année de naissance',
                'placeholder' => 'Choisir…',
                'choices' => self::buildAnneeChoices(),
            ]);
    }

    /**
     * @param list<string> $coursesDisponibles
     */
    public static function addDistanceManuelleField(FormBuilderInterface $builder, array $coursesDisponibles): void
    {
        $builder->add('distanceManuelle', ChoiceType::class, [
            'label' => 'Course (si dossard hors plage codée)',
            'required' => false,
            'placeholder' => 'Détection automatique par plage de dossards',
            'choices' => self::buildCoursesChoices($coursesDisponibles),
        ]);
    }
}
