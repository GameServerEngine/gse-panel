$(document).ready(function(){
	$('#search').parent('form').addClass('pull-right');

        $('.monitorbutton.size').click(function(){
                $(this).addClass('loading');
                $(this).bind("DOMSubtreeModified",function(){
                        $(this).removeClass('loading');
                });
        });

	$('#execute_operations').click(function(){
		$(this).replaceWith('<button id="execute_operations" class="btn btn-sm btn-primary" disabled=""><i class="fa fa-refresh fa-spin"></i> <span>Loading...</span></button>');
	});

	$('tr.maintr td:last-child').css('width','').css('padding','');

	$('table#servermonitor').wrap('<div class="table-responsive"/>');
	$('table#servermonitor td > a').addClass('label').addClass('label-primary').addClass('label-size');

	$('img[src="images/magnifglass.png"]').replaceWith('<i class="fa fa-search" aria-hidden="true"></i>');

	$('.main').addClass('main-content');

        $('[id^="refreshed"]').bind("DOMSubtreeModified",function(){
                $(this).find('.upload-image').addClass('btn').addClass('btn-sm').addClass('btn-primary');
		$(this).find('.player_monitor').css('border', '').addClass('table').addClass('table-sm').addClass('table-striped');

	});



	var responsive_hides = $('table#servermonitor > thead > tr > th:nth-child(2),table#servermonitor > thead > tr > th:nth-child(5),table#servermonitor > thead > tr > th:nth-child(6),table#servermonitor > tbody > tr > td:nth-child(2),table#servermonitor > tbody > tr > td:nth-child(5),table#servermonitor > tbody > tr > td:nth-child(6),table#servermonitor .owner');

	if ($(".serverId:not(.hide)")[0]){
		var cols = 3;
		var coll = 5;
	}else{
		var cols = 2;
		var coll = 4;
	}

	var $window = $(window);
	function checkWidth() {
		var windowsize = $window.width();
		if (windowsize < 992) {
			$(responsive_hides).addClass('hide');
			$('.expand-child > td:nth-child(1)').each(function(){
				$(this).attr('colspan', cols);
			});
		}else{
			$(responsive_hides).removeClass('hide');
			$('.expand-child > td:nth-child(1)').each(function(){
				$(this).attr('colspan', coll);
			});
		}
	}

	checkWidth();
	$(window).resize(checkWidth);


	$('.monitorButtonContainer table th').attr('colspan', 2);
});

$(window).load(function(){
	$('#mgamemanagerpgamemonitor .user_menu_link').each(function(){
		if(window.location.href.indexOf($(this).attr('href'))>0){
			$(this).attr('aria-expanded', 'true').parent('li').parent('ul').addClass('in').attr('aria-expanded', 'true').prev('a').attr('aria-expanded', 'true');
		}
	});

	$('#mgamemanagerpgamemonitor > .panel > a').each(function(){
		if(window.location.href.indexOf($(this).attr('link'))>0){
			$(this).attr('aria-expanded', 'true').removeAttr('class').next('ul').addClass('in').attr('aria-expanded', 'true');
		}
	});
});

