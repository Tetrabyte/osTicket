<?php

/*************************************************************************
	Basic OSTicket Advanced Functions Tool
	
	Ashley Unwin

**********************************************************************/

// SR-137 (2026-12-05): the five actions used to run from GET parameters pasted into SQL (and echoed the SQL back). They are now POST forms with the CSRF token
// (checked by staff.inc.php) and prepared statements; see includes/advfunctions_lib.php. Any logged-in staff member may use the tool, as before.
require('staff.inc.php');
require_once('includes/usersearch_lib.php');
require_once('includes/advfunctions_lib.php');
require_once(STAFFINC_DIR.'header.inc.php');

$adv = ['ok' => true, 'msg' => '', 'links' => []];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$adv = adv_handle($_POST,
		function ($sql, $types, $params) { return us_stmt_exec('db_prepare', $sql, $types, $params); },
		function ($sql, $types, $params) { return us_stmt_fetch('db_prepare', $sql, $types, $params); });
}
?>

<!doctype html>
<html lang="en">
  <head>
    <!-- Required meta tags -->
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
	<link rel="icon" type="image/png" href="favicon2.png">
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-1BmE4kWBq78iYhFldvKuhfTAU6auU8tT94WrHftjDbrCEXSU1oBoqyl2QvZ6jIW3" crossorigin="anonymous">
	  <style>
*, ::after, ::before {
  box-sizing: content-box;
}
a {
	text-decoration: none;
}
:root {
	--bs-body-bg : #eee;
}
body {
  font-family: "Lato", "Helvetica Neue", arial, helvetica, sans-serif;
  font-weight: 400;
  letter-spacing: 0.15px;
  -webkit-font-smoothing:antialiased;
          font-smoothing:antialiased;
}</style>
    <title>Advanced Functions</title>
  </head>
  <body>
  <br/><br/>
<?php if ($adv['msg'] !== '') {
	echo '<div class="alert ' . ($adv['ok'] ? 'alert-success' : 'alert-danger') . '" role="alert"><b>' . us_h($adv['msg']) . '</b>';
	if ($adv['msg'] === 'Tickets Unmerged') {
		echo '<br/>Please click the links below to access each unmerged ticket, then you can re-merge them where you need.<br/><br/>';
		foreach ($adv['links'] as $lid) { echo '<a class="no-pjax" href="/scp/tickets.php?id=' . (int)$lid . '" target="_blank"> Ticket </a> <br/>'; }
	}
	echo '</div>';
} ?>
		<div class="row">
			<div class="col-md-1" data-bs-toggle="modal" data-bs-target="#InfoModal" >
					<svg width="2em" height="2em" viewBox="0 0 16 16" class="bi bi-question-circle-fill" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
					  <path fill-rule="evenodd" d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zM5.496 6.033a.237.237 0 0 1-.24-.247C5.35 4.091 6.737 3.5 8.005 3.5c1.396 0 2.672.73 2.672 2.24 0 1.08-.635 1.594-1.244 2.057-.737.559-1.01.768-1.01 1.486v.105a.25.25 0 0 1-.25.25h-.81a.25.25 0 0 1-.25-.246l-.004-.217c-.038-.927.495-1.498 1.168-1.987.59-.444.965-.736.965-1.371 0-.825-.628-1.168-1.314-1.168-.803 0-1.253.478-1.342 1.134-.018.137-.128.25-.266.25h-.825zm2.325 6.443c-.584 0-1.009-.394-1.009-.927 0-.552.425-.94 1.01-.94.609 0 1.028.388 1.028.94 0 .533-.42.927-1.029.927z"/>
					</svg>
			</div>	
		</div>
		<div class="row">
			<div class="col-md-11">
			<h3>Post Switcher</h3>
			</div>
		</div>
		<div class="row">
			<div class="col-md-12">
				<form role="form" method="POST" class="form">
					<?php csrf_token(); ?>
					<div class="input-group" style="padding-bottom:5px">
							<input type="text" class="form-control" id="PostID" name="PostID" placeholder="Current Entry ID" />
							<input type="text" class="form-control" id="TikNum" name="TikNum" placeholder="Destination Ticket Number" autofocus />
							<button type="submit" class="form-control btn btn-primary">Switch</button>
					</div>
				</form>
			</div>
		</div>
		
		
		<hr>
		<div class="row">
			<div class="col-md-11">
			<h3>User Ticket Move</h3>
			</div>
		</div>
		<div class="row">
			<div class="col-md-12">
				<form role="form" method="POST" class="form">
					<?php csrf_token(); ?>
					<div class="input-group" style="padding-bottom:5px">
							<input type="text" class="form-control" id="OrigUser" name="OrigUser" placeholder="Original User ID"/>
							<input type="text" class="form-control" id="DestUser" name="DestUser" placeholder="Destination User ID" />
							<button type="submit" class="form-control btn btn-primary">Move</button>
					</div>
				</form>
			</div>
		</div>
		
		
		<hr>
		
		<div class="row">
			<div class="col-md-11">
			<h3>Silent Assign to James</h3>
			</div>
		</div>
		<div class="row">
			<div class="col-md-12">
				<form role="form" method="POST" class="form">
					<?php csrf_token(); ?>
					<div class="input-group" style="padding-bottom:5px">
							<input type="text" class="form-control" id="SilentJamesTikID" name="SilentJamesTikID" placeholder="TicketID"/>
							<button type="submit" class="form-control btn btn-primary">Assign</button>
					</div>
				</form>
			</div>
		</div>
		
		
		<hr>
		<div class="row">
			<div class="col-md-11">
			<h3>Change Ticket Subject</h3>
			</div>
		</div>
		<div class="row">
			<div class="col-md-12">
				<form role="form" method="POST" class="form">
					<?php csrf_token(); ?>
					<div class="input-group" style="padding-bottom:5px">
							<input type="text" class="form-control" id="ChangeTicket" name="ChangeTicket" placeholder="TicketID"/>
							<input type="text" class="form-control" id="ChangeSubject" name="ChangeSubject" placeholder="New Subject"/>
							<button type="submit" class="form-control btn btn-primary">Change</button>
					</div>
				</form>
			</div>
		</div>
		
		
		<hr>	
		
		<div class="row">
			<div class="col-md-11">
			<h3>Unmerge Tickets</h3>
			</div>
		</div>
		<div class="row">
			<div class="col-md-12">
				<form role="form" method="POST" class="form">
					<?php csrf_token(); ?>
					<div class="input-group" style="padding-bottom:5px">
							<input type="text" class="form-control" id="TicketNumber" name="TicketNumber" placeholder="Parent Ticket Number" />
							<button type="submit" class="form-control btn btn-primary">Unmerge</button>
					</div>
				</form>
			</div>
		</div>
		

		<hr>
		<div class="row">
			<div class="col-md-12">
				<a href="Drafts.php" class="btn btn-primary">Drafts</a>
			</div>
		</div>

		<div class="">
			<div class="panel-body">
				<div class="row">
					<div class="col-md-12">
						
						
						<?php

############################################################ Modals #################################################################						
					?>


					<!-- START Info MODAL -->
							<div class="modal fade" id="InfoModal">
								<div class="modal-dialog" style="width:75%; max-width:none">
									<div class="modal-content">
										<div class="modal-header" style="display:inline;">
											<button type="button" class="close" data-dismiss="modal">&times;</button>
											<h4 class="modal-title">System Info</h4>
										</div>
									
											<div class="modal-body">
												<b>System Design</b><br/>
												This system was designed to deal with several key issues in using OSTicket within an MSP environment.<br/>
												<ul>
													<li>Telephony integration for automatic contact lookup.</li>
													<li>Partial info lookup to speed up finding contacts.</li>
													<li>Quick ticket lists to reduce duplicate ticket creation by agents.</li>
												</ul>
												<b>Search:</b><br/>
												The system will search the Users Names and Organisation Names fields containing each word/part word entered into the search box<br/>
												This allows Agents to search based on part of a name and part of a company name. (e.g. 'John Acme' would return 'John Smith' from 'Acme Corporation').<br/>
												All words searched for must in the results.<br/>
												<br/>
												<b>Results:</b><br/>
												Results will be displayed for all matches, use the 'Select' option to see ticket info for an individual result.<br/>
												<br/>
												<b>Ticket Info:</b><br/>
												When a result is narrowed to a single entry, the system will display open user tickets, the last 5 closed user tickets, all open company tickets, 100 closed company tickets.<br/>
												This provides an overview of the users current situation.<br/>
												<br/>
												<b>Telephone Number Lookup:</b><br/>
												The system allows for a URL Variable based search on users telephone numbers.<br/>
												http(s)://ticket.system.domain/scp/UserSearch.php?tel=01234567890<br/>
												For GoIntegrator call events the tel variable should be set to:   %Call\CallerContact\Tel%<br/>
												Results are pulled from three fields, User Phone Number, User Notes, Organisation Phone Number.<br/>
												The inclusion of 'User Notes' allows for users to be searched via multiple numbers. (e.g. Work Number, Work Mobile, Personal Mobile)
												<br/>
												<br/>
												<b>Data Updates:</b><br/>
												When a result is narrowed to a single entry, Agents are able to update the following fields by clicking on them, User Phone, User Notes, Org Phone, Org Notes.<br/>	
											</div>
											
											<div class="modal-footer">
												<span class="mr-auto" style="font-size:9px">System Design by <a href="https://www.ashleyunwin.com">AshleyUnwin.com</a></span>
												<button type="button" id="closeBtn" class="btn btn-default" data-dismiss="modal">Close</button>
											</div>
										
									</div>
								</div>
							</div>
						<!-- END UpdateOrgNotes MODAL -->
					</div>
				</div>
			</div>            
		</div>
	<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.10.2/dist/umd/popper.min.js" integrity="sha384-7+zCNj/IqJ95wo16oMtfsKbZ9ccEh31eOz1HGyDuCQ6wgnyJNSYdrPa03rtR1zdB" crossorigin="anonymous"></script>
	<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.min.js" integrity="sha384-QJHtvGhmr9XOIpI6YVutG+2QOK9T+ZnN4kzFN1RtK3zEFEIsxhlmWl5/YESvpZ13" crossorigin="anonymous"></script>  
  </body>
</html>

<?php
require_once(STAFFINC_DIR.'footer.inc.php');
?>
<?php

?>
