import React, { useState, useEffect, useRef } from 'react';
import { useLocation } from 'react-router-dom';
import chatbotIcon from '../../aset/Icon Chatbot.png';
import { kirimPesan } from '../../layanan/layananChatBot';

const PESAN_SAMBUTAN = {
  role: 'assistant',
  content:
    'Halo! Saya **CafeBot** 🤖, asisten AI dari C.A.F.E. Job Portal.\n\nSaya bisa membantu kamu:\n- 🔍 Mencari lowongan pekerjaan cafe\n- 💡 Tips karir dan wawancara\n- ❓ Menjawab pertanyaan seputar platform\n\nAda yang bisa saya bantu?',
};

/**
 * Render markdown ringan (**tebal**, newline, bullet) sebagai elemen React
 * tanpa dangerouslySetInnerHTML untuk mencegah risiko XSS.
 */
const renderKontenPesan = (teks) => {
  const konten = String(teks ?? '');
  const baris = konten.split('\n');

  return baris.map((line, lineIdx) => {
    const segmen = line.split(/(\*\*.*?\*\*)/g);

    return (
      <React.Fragment key={lineIdx}>
        {segmen.map((bagian, segIdx) => {
          if (bagian.startsWith('**') && bagian.endsWith('**') && bagian.length > 4) {
            return (
              <strong key={segIdx} className="font-semibold">
                {bagian.slice(2, -2)}
              </strong>
            );
          }
          return <React.Fragment key={segIdx}>{bagian.replace(/•/g, '\u2022')}</React.Fragment>;
        })}
        {lineIdx < baris.length - 1 && <br />}
      </React.Fragment>
    );
  });
};

const FloatingChatbot = ({ isLoggedIn, userRole }) => {
  const [isOpen, setIsOpen] = useState(false);
  const [showTooltip, setShowTooltip] = useState(true);
  const [messages, setMessages] = useState([PESAN_SAMBUTAN]);
  const [input, setInput] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const messagesContainerRef = useRef(null);
  const inputRef = useRef(null);
  const location = useLocation();

  const allowedPaths = ['/', '/lowongan', '/perusahaan', '/status-lamaran', '/profil'];
  const isAllowedPath = allowedPaths.some((path) =>
    path === '/' ? location.pathname === '/' : location.pathname.startsWith(path)
  );

  useEffect(() => {
    const timer = setTimeout(() => setShowTooltip(false), 5000);
    return () => clearTimeout(timer);
  }, []);

  useEffect(() => {
    if (isAllowedPath) {
      setShowTooltip(true);
      const timer = setTimeout(() => setShowTooltip(false), 5000);
      return () => clearTimeout(timer);
    }
  }, [location.pathname, isAllowedPath]);

  // Gulir hanya area percakapan, bukan seluruh halaman.
  useEffect(() => {
    if (!isOpen) return;
    const container = messagesContainerRef.current;
    if (!container) return;
    container.scrollTo({
      top: container.scrollHeight,
      behavior: 'smooth',
    });
  }, [messages, loading, isOpen]);

  useEffect(() => {
    if (isOpen) {
      const timer = setTimeout(() => inputRef.current?.focus(), 80);
      return () => clearTimeout(timer);
    }
  }, [isOpen]);

  useEffect(() => {
    if (!isOpen) return;
    const handleEsc = (e) => {
      if (e.key === 'Escape') {
        setIsOpen(false);
      }
    };
    document.addEventListener('keydown', handleEsc);
    return () => document.removeEventListener('keydown', handleEsc);
  }, [isOpen]);

  const kirim = async () => {
    const teks = input.trim();
    if (!teks || loading) return;

    setInput('');
    setError(null);

    const pesanUser = { role: 'user', content: teks };
    const riwayat = [...messages, pesanUser];
    setMessages(riwayat);
    setLoading(true);

    try {
      const response = await kirimPesan(riwayat);
      setMessages((prev) => [...prev, response]);
    } catch (err) {
      setError('Gagal mengirim pesan. Silakan coba lagi.');
    } finally {
      setLoading(false);
    }
  };

  const handleKeyDown = (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      const teks = input.trim();
      if (!teks) {
        setError('Pertanyaan tidak boleh kosong');
        return;
      }
      kirim();
    }
  };

  const handleSendClick = () => {
    const teks = input.trim();
    if (!teks) {
      setError('Pertanyaan tidak boleh kosong');
      return;
    }
    kirim();
  };

  if (!isLoggedIn || userRole !== 'Pelamar' || !isAllowedPath) {
    return null;
  }

  return (
    <>
      {/* Layering: dropdown halaman (z-50) < backdrop (z-[55]) < CafeBot (z-[58]) < Navbar (z-[60]) < modal (z-[100]) < BottomNav mobile (z-[1100]) */}
      {isOpen && (
        <div
          className="fixed inset-0 z-[55] bg-black/20 backdrop-blur-[2px] md:bg-black/15"
          onClick={() => setIsOpen(false)}
          aria-hidden="true"
        />
      )}

      {/* Floating Chatbot Popup — batas tinggi dinamis diatur via .chatbot-popup di app.css berbasis --navbar-height */}
      {isOpen && (
        <section
          role="dialog"
          aria-modal="false"
          aria-label="Jendela Bantuan AI CafeBot"
          className="chatbot-popup fixed right-4 bottom-[calc(5.75rem+env(safe-area-inset-bottom))] z-[58] w-[calc(100vw-32px)] max-w-[400px] md:right-6 md:bottom-[6.25rem] md:w-[390px] md:max-w-[calc(100vw-48px)] flex flex-col bg-[#F3EDE6] rounded-[18px] shadow-[0_20px_50px_rgba(75,46,43,0.28)] border border-[#C69C6D]/40 overflow-hidden animate-chatbot-slide-up"
        >
          {/* Header */}
          <div className="shrink-0 h-[68px] px-4 flex items-center justify-between gap-3 bg-[#4B2E2B] text-[#F3EDE6] border-b border-[#C69C6D]/35">
            <div className="flex items-center gap-3 min-w-0">
              <div className="w-10 h-10 shrink-0 rounded-full bg-[#C69C6D]/20 border border-[#C69C6D]/40 flex items-center justify-center p-1.5">
                <img src={chatbotIcon} alt="Ikon CafeBot" className="w-full h-full object-contain" />
              </div>
              <div className="min-w-0">
                <p className="font-poppins font-semibold text-sm leading-tight truncate">
                  Bantuan AI - CafeBot
                </p>
                <p className="font-poppins text-[11px] text-[#F3EDE6]/75 leading-tight mt-0.5 flex items-center gap-1.5 truncate">
                  <span className="inline-block w-1.5 h-1.5 rounded-full bg-emerald-400 shrink-0" aria-hidden="true" />
                  <span className="truncate">Online • Asisten Karir Coffee Job</span>
                </p>
              </div>
            </div>
            <button
              type="button"
              onClick={() => setIsOpen(false)}
              className="shrink-0 w-9 h-9 rounded-full bg-white/10 hover:bg-[#C69C6D]/25 text-[#F3EDE6] flex items-center justify-center transition-colors focus:outline-none cursor-pointer"
              aria-label="Tutup chatbot"
              title="Tutup chatbot"
            >
              <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.2" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          {/* Messages Area */}
          <div
            ref={messagesContainerRef}
            className="chatbot-messages flex-1 min-h-0 overflow-y-auto overflow-x-hidden px-4 py-4 space-y-3 bg-[#FAF6F0]"
          >
            {messages.map((msg, idx) => (
              <div
                key={idx}
                className={`flex w-full min-w-0 ${msg.role === 'user' ? 'justify-end' : 'justify-start'}`}
              >
                <div
                  className={`max-w-[82%] min-w-0 break-words [overflow-wrap:anywhere] rounded-2xl px-3.5 py-2.5 text-[13px] leading-relaxed font-poppins ${
                    msg.role === 'user'
                      ? 'bg-[#4B2E2B] text-[#F3EDE6] rounded-br-sm shadow-sm'
                      : 'bg-white border border-[#E6DACB] text-[#3D2722] rounded-bl-sm shadow-[0_2px_8px_rgba(75,46,43,0.06)]'
                  }`}
                >
                  {renderKontenPesan(msg.content)}
                </div>
              </div>
            ))}
            {loading && (
              <div className="flex justify-start">
                <div
                  className="bg-white border border-[#E6DACB] rounded-2xl rounded-bl-sm px-4 py-3 shadow-[0_2px_8px_rgba(75,46,43,0.06)]"
                  aria-label="CafeBot sedang mengetik"
                >
                  <div className="flex items-center gap-1.5">
                    <div className="w-2 h-2 bg-[#C69C6D] rounded-full animate-bounce" style={{ animationDelay: '0ms' }} />
                    <div className="w-2 h-2 bg-[#C69C6D] rounded-full animate-bounce" style={{ animationDelay: '150ms' }} />
                    <div className="w-2 h-2 bg-[#C69C6D] rounded-full animate-bounce" style={{ animationDelay: '300ms' }} />
                  </div>
                </div>
              </div>
            )}
            {error && (
              <div
                role="alert"
                className="bg-red-50 border border-red-200 border-l-4 border-l-red-500 px-3 py-2.5 rounded-xl text-xs font-poppins text-red-700 break-words"
              >
                {error}
              </div>
            )}
          </div>

          {/* Input Area */}
          <div className="shrink-0 border-t border-[#E6DACB] bg-white px-3.5 py-3">
            <div className="flex items-end gap-2">
              <textarea
                ref={inputRef}
                value={input}
                onChange={(e) => {
                  setInput(e.target.value);
                  if (error) setError(null);
                }}
                onKeyDown={handleKeyDown}
                placeholder="Ketik pesan di sini..."
                rows={1}
                className="flex-1 min-w-0 max-h-24 resize-none rounded-xl border border-[#D4C5B5] bg-[#FAF6F0] px-3.5 py-2.5 text-[13px] font-poppins text-[#4B2E2B] placeholder:text-[#4B2E2B]/45 focus:outline-none focus:ring-2 focus:ring-[#C69C6D] focus:border-transparent focus:bg-white transition-colors"
                disabled={loading}
              />
              <button
                type="button"
                onClick={handleSendClick}
                disabled={loading || !input.trim()}
                className="shrink-0 h-[42px] px-4 rounded-xl bg-[#4B2E2B] text-[#F3EDE6] font-poppins text-[13px] font-semibold hover:bg-[#3A2220] disabled:opacity-50 disabled:cursor-not-allowed transition-colors flex items-center justify-center gap-1.5 cursor-pointer"
                aria-label="Kirim pesan"
              >
                <span>{loading ? '...' : 'Kirim'}</span>
                {!loading && (
                  <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.2" d="M5 12h14M13 5l7 7-7 7" />
                  </svg>
                )}
              </button>
            </div>
          </div>
        </section>
      )}

      {/* Launcher Button + Tooltip */}
      <div
        className={`fixed right-4 bottom-[calc(5.75rem+env(safe-area-inset-bottom))] z-[58] md:right-6 md:bottom-6 ${
          isOpen ? 'hidden md:flex' : 'flex'
        } items-end`}
      >
        {showTooltip && !isOpen && (
          <div className="absolute bottom-14 right-0 mb-2 animate-chatbot-fade-in pointer-events-none">
            <div className="bg-[#4B2E2B] text-[#F3EDE6] text-xs font-poppins font-medium px-3 py-2 rounded-xl shadow-lg whitespace-nowrap flex items-center gap-1.5 border border-[#C69C6D]/30">
              <span>Bantuan AI - CafeBot</span>
            </div>
          </div>
        )}

        <button
          type="button"
          onClick={() => setIsOpen((prev) => !prev)}
          className={`relative p-2 transition-transform duration-300 hover:scale-105 active:scale-95 focus:outline-none cursor-pointer ${
            isOpen ? 'rotate-12' : ''
          }`}
          aria-label={isOpen ? 'Tutup bantuan AI' : 'Buka bantuan AI - CafeBot'}
          aria-expanded={isOpen}
          title="Bantuan AI - CafeBot"
        >
          <img
            src={chatbotIcon}
            alt="Chatbot AI"
            className="w-11 h-11 md:w-12 md:h-12 object-contain drop-shadow-lg"
          />
          {!isOpen && (
            <span className="absolute -inset-0.5 bg-[#C69C6D] rounded-full opacity-25 animate-ping pointer-events-none" />
          )}
        </button>
      </div>

      <style>{`
        @keyframes chatbot-fade-in {
          from { opacity: 0; transform: translateY(8px); }
          to { opacity: 1; transform: translateY(0); }
        }
        @keyframes chatbot-slide-up {
          from { opacity: 0; transform: translateY(16px) scale(0.97); }
          to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .animate-chatbot-fade-in { animation: chatbot-fade-in 0.2s ease-out; }
        .animate-chatbot-slide-up { animation: chatbot-slide-up 0.22s ease-out; }
      `}</style>
    </>
  );
};

export default FloatingChatbot;
