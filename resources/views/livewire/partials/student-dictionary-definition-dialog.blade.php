<style>body:has(#dictModal[open]) { overflow: hidden; }</style>

<dialog id="dictModal" wire:ignore aria-label="Полное толкование"
        class="fixed inset-0 m-0 h-full w-full max-h-none max-w-none items-center justify-center overflow-hidden border-0 bg-transparent p-4 text-inherit open:flex sm:p-6 backdrop:bg-transparent">
    <div class="absolute inset-0 bg-gray-900/60 backdrop-blur-sm" onclick="closeSanskritModal()"></div>

    <div class="relative bg-white w-full max-w-2xl rounded-[2rem] shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
        <button type="button" autofocus aria-label="Закрыть толкование"
                onclick="closeSanskritModal()" class="absolute top-5 right-5 w-10 h-10 bg-gray-50 hover:bg-red-50 text-gray-400 hover:text-red-500 rounded-full flex items-center justify-center transition-colors z-20">
            <i class="fas fa-times text-lg"></i>
        </button>

        <div class="bg-gray-50 p-8 sm:p-10 text-center relative overflow-hidden">
            <div class="absolute top-0 right-0 w-40 h-40 bg-brand/10 blur-3xl rounded-full -mr-10 -mt-10 pointer-events-none"></div>

            <h2 id="modal-deva-title" class="text-6xl sm:text-7xl font-bold text-[#E3122C] mb-6 font-sanskrit relative z-10"></h2>

            <div class="flex items-center justify-center gap-4 text-xl sm:text-2xl relative z-10">
                <span id="modal-iast-title" class="font-bold text-gray-900"></span>
                <span id="modal-cyrillic-title" class="text-gray-500"></span>
            </div>
        </div>

        <div role="region" aria-labelledby="modal-trans-label" tabindex="0"
             class="p-8 sm:p-10 overflow-y-auto custom-scrollbar focus-visible:outline-2 focus-visible:-outline-offset-2">
            <h4 id="modal-trans-label" class="text-xs font-bold text-gray-400 uppercase tracking-widest mb-3">Перевод и значение</h4>
            <div id="modal-trans-body" class="text-gray-800 text-lg leading-relaxed whitespace-pre-line"></div>
        </div>

        <div class="bg-white border-t border-gray-100 p-6 flex flex-col sm:flex-row items-center justify-between gap-4">
            <div class="text-sm font-bold text-gray-400 flex items-center bg-gray-50 px-4 py-2 rounded-xl">
                <i class="fas fa-book mr-2"></i>
                <span id="modal-dict-name"></span>
                <span id="modal-dict-page" class="ml-1"></span>
            </div>

            <div class="flex gap-3">
                <button onclick="playSanskritAudio(window.currentModalAudioText)" class="px-5 py-2.5 bg-blue-50 hover:bg-blue-100 text-blue-600 font-bold rounded-xl transition-colors flex items-center">
                    <i class="fas fa-volume-up mr-2"></i> Слушать
                </button>
                <button onclick="copySanskritText(window.currentModalCopyText, this)" class="px-5 py-2.5 bg-brand/10 hover:bg-brand/20 text-brand font-bold rounded-xl transition-colors flex items-center w-[160px] justify-center">
                    <i class="fas fa-copy mr-2"></i>
                    <span>Копировать</span>
                </button>
            </div>
        </div>
    </div>
</dialog>
