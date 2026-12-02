document.addEventListener('click',function(e){
  var c=e.target.closest('[data-wwa-copy]');
  if(c){var t=c.getAttribute('data-wwa-copy'),l=c.textContent;
    var ok=function(){c.textContent='Tersalin ✓';setTimeout(function(){c.textContent=l},2500)};
    if(navigator.clipboard){navigator.clipboard.writeText(t).then(ok,function(){prompt('Salin:',t)})}else{prompt('Salin:',t)}return;}
  var s=e.target.closest('[data-wwa-share]');
  if(s){e.preventDefault();window.open('https://wa.me/?text='+encodeURIComponent(s.getAttribute('data-wwa-share')+'\n'+location.href.split('#')[0]),'_blank','noopener');return;}
  var p=e.target.closest('[data-wwa-print]');
  if(p){document.querySelectorAll('.gw details').forEach(function(d){d.open=true});window.print();}
});
