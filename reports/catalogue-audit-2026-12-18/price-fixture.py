"""Иллюстрация условий фильтрации, а не тест Laravel или копия цен школы."""
import sqlite3

def compare():
    with sqlite3.connect(":memory:") as db:
        db.executescript("""
        CREATE TABLE courses(id INTEGER, format TEXT, visible INTEGER, public INTEGER);
        CREATE TABLE tariffs(course_id INTEGER, type TEXT, block_half INTEGER, active INTEGER, price INTEGER);
        INSERT INTO courses VALUES
          (1,'live',1,1),(2,'recorded',1,1),(3,'live',1,0),(4,'live',0,1);
        INSERT INTO tariffs VALUES
          (1,'block',NULL,1,3000),(1,'block',1,1,1000),(2,'block',NULL,1,0),
          (3,'block',NULL,1,10),(4,'block',NULL,1,20),(1,'block',NULL,0,30);
        """)
        query = """
        SELECT MIN(t.price) FROM tariffs t JOIN courses s ON s.id=t.course_id
         WHERE t.active=1 AND t.type='block' AND s.visible=1 AND s.public=1
        """
        cases = [
            ("current", "", 0),
            ("whole_only", " AND t.block_half IS NULL", 0),
            ("live_whole", " AND t.block_half IS NULL AND s.format='live'", 3000),
        ]
        for name, condition, expected in cases:
            got = db.execute(query + condition).fetchone()[0]
            assert got == expected, (name, got, expected)
            print(f"{name}: {got}")
if __name__ == "__main__":
    compare()
