@if(session('status'))<div class="catalog-success" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="catalog-alert" role="alert" tabindex="-1" data-product-errors><strong>No se completó la operación.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
