<?php

namespace App\Form;

use App\Model\EquipeInscriptionData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire factorisé d'inscription / modification d'une équipe DUO ou TRIO sur place.
 * Équivalent modernisé des formulaires legacy 15_GET_run_form_ajout_COUREUR_EQUIPE*.php.
 */
class EquipeInscriptionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $coursesDisponibles */
        $coursesDisponibles = $options['courses_disponibles'];

        CoureurFormSupport::addDossardField($builder);

        $builder
            ->add('nomEquipe', TextType::class, [
                'label' => "Nom de l'équipe",
                'required' => false,
                'attr' => [
                    'maxlength' => 50,
                    'placeholder' => "Facultatif (ex. LES GALOPINS)",
                    'list' => 'clubsExistantsDatalist',
                    'autocomplete' => 'off',
                ],
            ])
            ->add('membres', CollectionType::class, [
                'entry_type' => MembreEquipeType::class,
                'entry_options' => ['label' => false],
                'allow_add' => false,
                'allow_delete' => false,
                'by_reference' => false,
            ]);

        CoureurFormSupport::addDistanceManuelleField($builder, $coursesDisponibles);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EquipeInscriptionData::class,
            'courses_disponibles' => [],
        ]);
        $resolver->setAllowedTypes('courses_disponibles', 'array');
    }
}
