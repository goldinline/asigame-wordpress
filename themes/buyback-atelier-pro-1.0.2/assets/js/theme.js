(function(){
  var toggle = document.querySelector('.nav-toggle');
  var nav = document.getElementById('primary-menu');
  if(!toggle || !nav) return;
  function open(){ nav.classList.add('open'); toggle.setAttribute('aria-expanded','true'); document.body.style.overflow='hidden'; }
  function close(){ nav.classList.remove('open'); toggle.setAttribute('aria-expanded','false'); document.body.style.overflow=''; }
  toggle.addEventListener('click', function(){ (nav.classList.contains('open')? close : open)(); });
  document.addEventListener('keyup', function(e){ if(e.key==='Escape') close(); });
  nav.addEventListener('click', function(e){ if(e.target.tagName==='A') close(); });
})();