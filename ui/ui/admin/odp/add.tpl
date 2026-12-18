{include file="sections/header.tpl"}

<div class="row">
	<div class="col-sm-12 col-md-12">
	    <div class="panel panel-primary panel-hovered panel-stacked mb30">
		    <div class="panel-heading">{Lang::T('Add Optical Distribution Points')}</div>
		    <div class="panel-body">

                <form class="form-horizontal" method="post" role="form" action="{Text::url('')}odp/add-post" >
                    <div class="form-group">
						<label class="col-md-2 control-label">{Lang::T('Name')}</label>
						<div class="col-md-6">
							<input type="text" class="form-control" id="name" name="name">
						</div>
                    </div>
                    <div class="form-group">
						<label class="col-md-2 control-label">{Lang::T('Port Amount')}</label>
						<div class="col-md-6">
							<input type="number" class="form-control" id="port_amount" name="port_amount" placeholder="8" max="16">
						</div>
                    </div>
                    <div class="form-group">
						<label class="col-md-2 control-label">{Lang::T('Attenuation')}</label>
						<div class="col-md-6">
							<input type="text" class="form-control" id="attenuation" name="attenuation" placeholder="-18.15">
						</div>
                    </div>
                    <div class="form-group">
						<label class="col-md-2 control-label">{Lang::T('Address')}</label>
						<div class="col-md-6">
							<textarea name="address" id="address" class="form-control"></textarea>
						</div>
                    </div>
                    <div class="form-group">
						<label class="col-md-2 control-label">{Lang::T('Coordinates')}</label>
						<div class="col-md-6">
							<input type="text" name="coordinates" id="coordinates" class="form-control"
                                   placeholder="6.465422, 3.406448" value="">
                            <div id="map" class="mt-2" style="width: 100%; height: 200px; min-height: 150px;"></div>
						</div>
                    </div>
                    <div class="form-group">
                        <label class="col-md-2 control-label">{Lang::T('Coverage (meters)')}</label>
                        <div class="col-md-6">
                            <input type="number" name="coverage" id="coverage" class="form-control"
                                   placeholder="500" value="0">
                        </div>
                    </div>
					<div class="form-group">
						<div class="col-lg-offset-2 col-lg-10">
							<button class="btn btn-primary" onclick="return ask(this, '{Lang::T("Continue the ODP addition process?")}')" type="submit">{Lang::T('Save Changes')}</button>
							Or <a href="{Text::url('')}odp/list">{Lang::T('Cancel')}</a>
						</div>
					</div>
                </form>
			</div>
		</div>
	</div>
</div>

{literal}
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            var coordInput = document.getElementById('coordinates');
            var cmap = CuarteroMap.create('map', {
                mode: 'picker',
                showLocate: true,
                onPick: function(lat, lng) {
                    if (coordInput) coordInput.value = lat + ',' + lng;
                }
            });
            if (coordInput && cmap) {
                coordInput.addEventListener('change', function() {
                    var c = CuarteroMap.parseCoords(this.value);
                    if (c) {
                        cmap.setPickerPin(c[0], c[1], false);
                        cmap.setCenter(c[0], c[1]);
                    }
                });
            }
        });
    </script>
{/literal}

{include file="sections/footer.tpl"}
