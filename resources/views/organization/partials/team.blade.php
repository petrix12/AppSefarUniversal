@if($children->has($parent->id))
    <ul class="organization-team">
        @foreach($children->get($parent->id) as $member)
            <li>
                @include('organization.partials.person', ['position' => $member, 'leadership' => in_array($member->key, ['atc', 'ventas'], true)])
                @include('organization.partials.team', ['parent' => $member, 'children' => $children])
            </li>
        @endforeach
    </ul>
@endif
