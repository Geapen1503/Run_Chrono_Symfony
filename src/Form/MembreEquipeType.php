<?php

namespace App\Form;

use App\Model\MembreEquipeData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Sous-formulaire réutilisable pour un coureur membre d'une équipe (DUO ou TRIO).
 */
class MembreEquipeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        CoureurFormSupport::addIdentiteFields($builder);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MembreEquipeData::class,
        ]);
    }
}
