@props(['user'])
@if($user->isFamilySubscriber())<span class="adm-tag is-bon">Famille payé</span>@endif
@if($user->family_granted_at)<span class="adm-tag is-attention">Famille offert</span>
@elseif(! $user->isFamilySubscriber())<span class="adm-tag">{{ $user->familyMembership ? 'Membre d’une famille' : 'Gratuit' }}</span>@endif
